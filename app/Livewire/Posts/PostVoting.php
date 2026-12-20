<?php

namespace App\Livewire\Posts;

use App\Enums\PostStatus;
use App\Enums\VoteType;
use App\Livewire\Concerns\CastsPostVotes;
use App\Livewire\Concerns\CreditsGameSiteActivity;
use App\Livewire\Concerns\OpensAuthModal;
use App\Models\Post;
use App\Support\Votes\WaitingVoters;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** @property-read Post|null $post */
final class PostVoting extends Component
{
    use CastsPostVotes, CreditsGameSiteActivity, OpensAuthModal;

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

    public function vote(string $type): void
    {
        $this->error = '';
        // From here on the post as it is: a refusal below — the post gone, a vote
        // no longer allowed — is drawn beside the buttons it now has.
        $this->hasPreloadedState = false;

        $voteType = VoteType::tryFrom($type);

        if ($voteType === null) {
            return;
        }

        $error = $this->castPostVote($this->postId, $this->post, $voteType);

        if ($error === null) {
            // The counts as the vote left them.
            unset($this->post);
            $this->loadedPost = null;
        }

        $this->error = $error ?? '';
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
            $waits => $waiter === null ? null : $this->waitingPostVote($waiter->owner, $this->postId)?->value,
            default => $user === null ? null : $this->memberPostVote($post, $user)?->value,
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
}
