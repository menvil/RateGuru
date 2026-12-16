<?php

namespace App\Livewire\Voting;

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Games\CreditGameSiteActivityAction;
use App\Actions\Rating\VoteRatingOptionAction;
use App\Actions\Votes\CastWaitingVoteAction;
use App\Enums\AuthTrigger;
use App\Enums\UserActivity;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Livewire\Concerns\CreditsGameSiteActivity;
use App\Livewire\Concerns\OpensAuthModal;
use App\Livewire\Votes\WaitingVotesBar;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Engagement\SiteFacts;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Observability\GuestVoteAttemptLog;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVoteDistribution;
use App\Support\Votes\WaitingVoters;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class RatingVoting extends Component
{
    use CreditsGameSiteActivity, OpensAuthModal;

    protected string $viewName = 'livewire.voting.rating-voting';

    protected string $votedEventName = 'rating-voted';

    public ?Post $post = null;

    public string $groupKey;

    public string $error = '';

    public string $variant = 'default';

    public bool $hasPreloadedState = false;

    public array $preloadedDistribution = [];

    public ?int $preloadedSelectedOptionId = null;

    /** Whether the answer preloaded is one waiting for an account (docs/architecture/guest-votes.md). */
    #[Locked]
    public bool $preloadedWaiting = false;

    /**
     * The group as the list that drew this card loaded it, active options
     * and all. Protected, so it lives for the first render only: every later
     * request reads the group as it is then.
     */
    protected ?RatingGroup $drawnGroup = null;

    /**
     * The post this copy hears votes for, fixed when it is drawn: its event
     * name must not change, nor fail, when the post it holds goes away and
     * comes back (onRatingVoted).
     */
    #[Locked]
    public int $listenPostId = 0;

    public function mount(?RatingGroup $group = null): void
    {
        $this->drawnGroup = $group;
        $this->listenPostId = (int) $this->post?->id;
    }

    /**
     * Re-sync this component when a rating vote happens for the same post +
     * group, so results stay in sync across the feed card and the open post
     * drawer / page without reloading the whole card. The event is named for
     * the post and the group: only their copies hear it, not every question
     * on every card of the feed.
     */
    #[On('rating-voted.{listenPostId}.{groupKey}')]
    public function onRatingVoted(int $postId, string $groupKey): void
    {
        // By the post it was drawn for, so a copy whose post went away finds it again once it is back.
        if ($this->listenPostId === $postId && $this->groupKey === $groupKey) {
            $this->hasPreloadedState = false;
            $this->post = Post::query()->published()->find($postId);
        }
    }

    public function vote(
        int $optionId,
        RatingConfigurationManager $configuration,
        VoteRatingOptionAction $voteRatingOption,
        GuestVoteAttemptLog $guestVoteAttempts,
        WaitingVoters $voters,
        CastWaitingVoteAction $castWaiting,
    ): void {
        $this->error = '';

        $user = auth()->user();

        if ($voters->waits($user)) {
            if ($user === null) {
                $guestVoteAttempts->record('rating', [
                    'post_id' => $this->post?->id,
                    'rating_group' => $this->groupKey,
                    'rating_option_id' => $optionId,
                ]);
            }

            $this->answerAndWait($optionId, $configuration, $voters, $castWaiting);

            return;
        }

        if ($user === null) {
            $guestVoteAttempts->record('rating', [
                'post_id' => $this->post?->id,
                'rating_group' => $this->groupKey,
                'rating_option_id' => $optionId,
            ]);

            // Signing in cannot bring back a post or an option that is gone:
            // that is the answer then, as a member gets it, not the dialog.
            if ($this->post === null || ! $this->post->canReceiveRatingVotes()) {
                $this->error = __('ui.post.unavailable');

                return;
            }

            if ($this->activeOption($configuration, $optionId) === null) {
                $this->error = __('ui.voting.option_unavailable');

                return;
            }

            $this->error = __('ui.voting.sign_in_to_vote');
            $this->askGuestToAuthenticate(AuthTrigger::Rating);

            return;
        }

        if ($this->post === null) {
            $this->error = __('ui.post.unavailable');

            return;
        }

        if (! $user->can('vote', $this->post)) {
            return;
        }

        $option = $this->activeOption($configuration, $optionId);

        if ($option === null) {
            $this->error = __('ui.voting.option_unavailable');

            return;
        }

        // Whether the question had an answer of theirs already: a changed answer is no new vote.
        $answered = RatingVote::query()
            ->where('user_id', $user->id)
            ->where('post_id', $this->post->id)
            ->where('rating_group_id', $option->rating_group_id)
            ->exists();

        try {
            $voteRatingOption->handle($user, $this->post, $option);
        } catch (CannotVoteForRatingOptionException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->hasPreloadedState = false;
        $postId = (int) $this->post->id;
        $this->creditGame(fn (CreditGameSiteActivityAction $credit) => $credit->ratingAnswered($user, $postId, $this->groupKey, app(GameVisitorResolver::class)->browserHash()));

        if (! $answered) {
            $now = CarbonImmutable::now();
            app(RecordUserActivityAction::class)->quietly($user, UserActivity::Voted, $postId, app(GameVisitorResolver::class)->browserHash(), $now);
            app(SiteFacts::class)->answeredRating($user, $this->post, (int) $option->rating_group_id, $now);
        }
        $this->dispatch($this->votedEvent(), postId: $this->post->id, groupKey: $this->groupKey);
    }

    /**
     * A guest's answer, or an unconfirmed account's, while guest votes are on: it waits for the account, shown
     * as the viewer's beside the answers so far, never among them (docs/architecture/guest-votes.md).
     */
    private function answerAndWait(int $optionId, RatingConfigurationManager $configuration, WaitingVoters $voters, CastWaitingVoteAction $cast): void
    {
        if ($this->post === null || ! $this->post->canReceiveRatingVotes()) {
            $this->error = __('ui.post.unavailable');

            return;
        }

        $option = $this->activeOption($configuration, $optionId);

        if ($option === null) {
            $this->error = __('ui.voting.option_unavailable');

            return;
        }

        $voter = $voters->casting(auth()->user());

        if ($voter === null) {
            return;
        }

        $postId = (int) $this->post->id;

        try {
            $answer = $cast->onRating($voter, $this->post, $option);
        } catch (CannotVoteForRatingOptionException $e) {
            $this->error = $e->getMessage();

            return;
        }

        // A new answer, not one changed, counts on the browser's visit as a member's does.
        if ($answer === CastWaitingVoteAction::ANSWER_NEW) {
            app(RecordUserActivityAction::class)->waitingVoteQuietly($postId, $voter->browserHash, CarbonImmutable::now());
        }

        $this->hasPreloadedState = false;
        $this->dispatch($this->votedEvent(), postId: $this->post->id, groupKey: $this->groupKey);
        $this->dispatch(WaitingVotesBar::CAST);
    }

    /** The vote's event, named for this post and group (onRatingVoted). */
    private function votedEvent(): string
    {
        return $this->votedEventName.'.'.$this->listenPostId.'.'.$this->groupKey;
    }

    /**
     * The option asked for, while it is still one of this group's active
     * options; archived counts as inactive whatever its flag says, as
     * VoteRatingOptionAction counts it.
     */
    private function activeOption(RatingConfigurationManager $configuration, int $optionId): ?RatingOption
    {
        return $configuration->activeGroupByKey($this->groupKey)?->options
            ->whereNull('archived_at')
            ->firstWhere('id', $optionId);
    }

    public function render(
        RatingConfigurationManager $configuration,
        RatingVoteDistribution $voteDistribution,
        WaitingVoters $voters,
        WaitingVotesQuery $waitingVotes,
    ): View {
        $group = $this->drawnGroup?->key === $this->groupKey
            ? $this->drawnGroup
            : $configuration->activeGroupByKey($this->groupKey);
        $selectedOptionId = $this->hasPreloadedState ? $this->preloadedSelectedOptionId : null;
        $waiting = $this->hasPreloadedState && $this->preloadedWaiting;
        $user = auth()->user();
        $waits = $voters->waits($user);
        $canVote = $this->post !== null && ($waits ? Gate::allows('voteWhileWaiting', $this->post) : ($user === null || $user->can('vote', $this->post)));
        // Ownership must be derived from the post itself: since the vote
        // policy also fails for restricted lifecycle states, "! $canVote"
        // no longer implies "own post".
        $isOwnPost = $this->post !== null && $user !== null
            && (int) $this->post->user_id === (int) $user->id;
        $distribution = $this->hasPreloadedState
            ? $this->preloadedDistribution
            : ($group === null || $this->post === null
            ? []
            : $voteDistribution->forPostAndGroup($this->post, $group));

        $waiter = $waits && ! $this->hasPreloadedState && $group !== null && $this->post !== null ? $voters->current($user) : null;

        if ($waiter !== null) {
            $selectedOptionId = $waitingVotes->ratingAnswers($waiter->owner, [(int) $this->post->id])[$this->post->id.':'.$group->id] ?? null;
            $waiting = $selectedOptionId !== null;
        } elseif (! $waits && ! $this->hasPreloadedState && $group !== null && $this->post !== null && auth()->check()) {
            $selectedOptionId = RatingVote::query()
                ->where('user_id', auth()->id())
                ->where('post_id', $this->post->id)
                ->where('rating_group_id', $group->id)
                ->value('rating_option_id');
        }

        return view($this->viewName, [
            'distribution' => $distribution,
            'group' => $group,
            'isOwnPost' => $isOwnPost,
            'selectedOptionId' => $selectedOptionId,
            'votingDisabled' => ! $canVote,
            // The viewer's answer waits for an account: shown as theirs, never among the counts.
            'waiting' => $waiting,
        ]);
    }
}
