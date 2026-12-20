<?php

namespace App\Livewire\Voting;

use App\Livewire\Concerns\AnswersRatingQuestions;
use App\Livewire\Concerns\CreditsGameSiteActivity;
use App\Livewire\Concerns\OpensAuthModal;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVoteDistribution;
use App\Support\Votes\WaitingVoters;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class RatingVoting extends Component
{
    use AnswersRatingQuestions, CreditsGameSiteActivity, OpensAuthModal;

    protected string $viewName = 'livewire.voting.rating-voting';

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

    public function vote(int $optionId): void
    {
        $error = $this->answerRatingQuestion($this->post, $this->groupKey, $optionId);

        if ($error === null) {
            $this->hasPreloadedState = false;
        }

        $this->error = $error ?? '';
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
