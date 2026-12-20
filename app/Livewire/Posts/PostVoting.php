<?php

namespace App\Livewire\Posts;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Games\CreditGameSiteActivityAction;
use App\Actions\Votes\CastWaitingVoteAction;
use App\Actions\Votes\VotePostAction;
use App\Enums\AuthTrigger;
use App\Enums\PostStatus;
use App\Enums\UserActivity;
use App\Enums\VoteType;
use App\Exceptions\Votes\CannotVoteException;
use App\Livewire\Concerns\CreditsGameSiteActivity;
use App\Livewire\Concerns\OpensAuthModal;
use App\Livewire\Votes\WaitingVotesBar;
use App\Models\Post;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Observability\GuestVoteAttemptLog;
use App\Support\Votes\WaitingVoters;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** @property-read Post|null $post */
final class PostVoting extends Component
{
    use CreditsGameSiteActivity, OpensAuthModal;

    public int $postId;

    public string $variant = 'buttons';

    public string $error = '';

    /**
     * What the list that drew this card already read for the whole page —
     * the counts, the viewer's vote, whether they may vote — so the first
     * render asks nothing of its own. Dropped once anything here changes.
     */
    #[Locked]
    public bool $hasPreloadedState = false;

    #[Locked]
    public int $preloadedUpvotes = 0;

    #[Locked]
    public int $preloadedDownvotes = 0;

    #[Locked]
    public ?string $preloadedVote = null;

    #[Locked]
    public bool $preloadedCanVote = false;

    /** Whether the viewer's vote preloaded is one waiting for an account (docs/architecture/guest-votes.md). */
    #[Locked]
    public bool $preloadedWaiting = false;

    /**
     * The post as the page that draws this already loaded it — the post page,
     * the panel — for this first render alone: it is not kept between
     * requests, where the post is asked for again as it is now.
     */
    private ?Post $loadedPost = null;

    public function mount(?Post $post = null): void
    {
        if ($post !== null && $post->getKey() === $this->postId && $post->status === PostStatus::Published) {
            $this->loadedPost = $post;
        }
    }

    public function getPostProperty(): ?Post
    {
        return $this->loadedPost ?? Post::query()
            ->published()
            ->find($this->postId);
    }

    public function vote(
        string $type,
        VotePostAction $votePostAction,
        GuestVoteAttemptLog $guestVoteAttempts,
        WaitingVoters $voters,
        CastWaitingVoteAction $castWaiting,
    ): void {
        $this->error = '';
        // From here on the post as it is: a refusal below — the post gone, a vote
        // no longer allowed — is drawn beside the buttons it now has.
        $this->hasPreloadedState = false;

        $voteType = VoteType::tryFrom($type);

        if ($voteType === null) {
            return;
        }

        $user = auth()->user();

        if ($voters->waits($user)) {
            if ($user === null) {
                $guestVoteAttempts->record('post', ['post_id' => $this->postId, 'vote' => $voteType->value]);
            }

            $this->voteAndWait($voteType, $voters, $castWaiting);

            return;
        }

        if ($user === null) {
            $guestVoteAttempts->record('post', ['post_id' => $this->postId, 'vote' => $voteType->value]);

            // Signing in cannot bring back a post that is gone: that is the
            // answer then, as a member gets it, not the sign-in dialog.
            if ($this->post === null) {
                $this->error = __('ui.post.unavailable');

                return;
            }

            $this->error = __('ui.voting.sign_in_to_vote');
            $this->dispatch('post-vote-error', postId: $this->postId, message: $this->error);
            $this->askGuestToAuthenticate(AuthTrigger::Vote);

            return;
        }

        $post = $this->post;

        if ($post === null) {
            $this->error = __('ui.post.unavailable');

            return;
        }

        if (! $user->can('vote', $post)) {
            return;
        }

        $currentVote = $this->currentVoteFor($post);

        if ($currentVote === $voteType) {
            return;
        }

        $voteToApply = $voteType;

        try {
            $cast = $votePostAction->handle($user, $post, $voteToApply);
        } catch (CannotVoteException $e) {
            $this->error = $e->getMessage();
            $this->dispatch('post-vote-error', postId: $this->postId, message: $this->error);

            return;
        }

        unset($this->post);
        $this->loadedPost = null;

        $this->creditGame(fn (CreditGameSiteActivityAction $credit) => $credit->postVoteChanged($user, $this->postId, app(GameVisitorResolver::class)->browserHash()));

        // A vote cast where there was none, as the action found it under its lock — not as read above,
        // which a concurrent vote can have changed; one taken back or turned the other way is no new vote.
        if ($cast) {
            $now = CarbonImmutable::now();
            app(RecordUserActivityAction::class)->quietly($user, UserActivity::Voted, $this->postId, app(GameVisitorResolver::class)->browserHash(), $now);
            app(SiteFacts::class)->votedOnPost($user, $post, $now);
        }

        $this->dispatch('post-voted', postId: $this->postId);
        $this->dispatch('post-voted.'.$this->postId, postId: $this->postId);
    }

    /**
     * A guest's vote, or an unconfirmed account's, while guest votes are on: it waits for the account, shown as
     * the viewer's, never in the post's counts (docs/architecture/guest-votes.md). The same arrow again changes
     * nothing, as for a member; the other takes the vote back.
     */
    private function voteAndWait(VoteType $type, WaitingVoters $voters, CastWaitingVoteAction $cast): void
    {
        $post = $this->post;

        if ($post === null) {
            $this->error = __('ui.post.unavailable');

            return;
        }

        $voter = $voters->casting(auth()->user());

        if ($voter === null || $this->waitingVoteFor($voter->owner) === $type) {
            return;
        }

        try {
            $waits = $cast->onPost($voter, $post, $type);
        } catch (CannotVoteException $e) {
            $this->error = $e->getMessage();
            $this->dispatch('post-vote-error', postId: $this->postId, message: $this->error);

            return;
        }

        // A new vote, not one taken back, counts on the browser's visit as a member's does.
        if ($waits) {
            app(RecordUserActivityAction::class)->waitingVoteQuietly($this->postId, $voter->browserHash, CarbonImmutable::now());
        }

        $this->dispatch('post-voted', postId: $this->postId);
        $this->dispatch('post-voted.'.$this->postId, postId: $this->postId);
        $this->dispatch(WaitingVotesBar::CAST);
    }

    /**
     * Its post's other copies — the card and the drawer — hear the vote by
     * the event named for the post; every card of the feed would hear the
     * plain one, which the page's own script and the post page listen to.
     */
    #[On('post-voted.{postId}')]
    public function refreshAfterPostVote(int $postId): void
    {
        if ($postId === $this->postId) {
            unset($this->post);
            $this->loadedPost = null;
            $this->hasPreloadedState = false;
        }
    }

    public function render(WaitingVoters $voters): View
    {
        $markWaiting = $voters->settings()->markWaiting;

        if ($this->hasPreloadedState) {
            return $this->voting(true, $this->preloadedUpvotes, $this->preloadedDownvotes, $this->preloadedVote, $this->preloadedCanVote, $this->preloadedWaiting, $markWaiting);
        }

        $post = $this->post;
        $user = auth()->user();
        $waits = $voters->waits($user);
        $waiter = $waits ? $voters->current($user) : null;
        $vote = match (true) {
            $post === null => null,
            $waits => $waiter === null ? null : $this->waitingVoteFor($waiter->owner)?->value,
            default => $this->currentVoteFor($post)?->value,
        };

        return $this->voting(
            $post !== null,
            (int) $post?->upvotes_count,
            (int) $post?->downvotes_count,
            $vote,
            $post !== null && ($waits ? Gate::allows('voteWhileWaiting', $post) : ($user === null || $user->can('vote', $post))),
            $waits && $vote !== null,
            $markWaiting,
        );
    }

    private function voting(bool $available, int $upvotes, int $downvotes, ?string $currentVote, bool $canVote, bool $waiting = false, bool $markWaiting = true): View
    {
        return view('livewire.posts.post-voting', [
            'available' => $available,
            'upvotes' => $upvotes,
            'downvotes' => $downvotes,
            'currentVote' => $currentVote,
            'upActive' => $currentVote === VoteType::Up->value,
            'downActive' => $currentVote === VoteType::Down->value,
            'votingDisabled' => ! $canVote,
            'score' => $upvotes - $downvotes,
            // The viewer's vote waits for an account: drawn as theirs, never in the counts.
            'waiting' => $waiting,
            'markWaiting' => $markWaiting,
        ]);
    }

    /** The viewer's vote on this post waiting for an account, under their owner key. */
    private function waitingVoteFor(string $owner): ?VoteType
    {
        $vote = app(WaitingVotesQuery::class)->postVotes($owner, [$this->postId])[$this->postId] ?? null;

        return $vote === null ? null : VoteType::tryFrom($vote);
    }

    private function currentVoteFor(Post $post): ?VoteType
    {
        if (! auth()->check()) {
            return null;
        }

        return $post->postVotes()
            ->where('user_id', auth()->id())
            ->first()
            ?->type;
    }
}
