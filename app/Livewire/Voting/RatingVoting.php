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
use App\Support\Rating\RatingScaleLine;
use App\Support\Rating\RatingVoteDistribution;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Rating\ViewerRatingScales;
use App\Support\Votes\WaitingVoters;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** @phpstan-import-type RatingVotingState from RatingVotingStateLoader */
class RatingVoting extends Component
{
    use AnswersRatingQuestions, CreditsGameSiteActivity, OpensAuthModal;

    /** @var view-string */
    protected string $viewName = 'livewire.voting.rating-voting';

    public ?Post $post = null;

    public string $groupKey;

    public string $error = '';

    public string $variant = 'default';

    /**
     * The group as the page that draws this loaded it — the post page, the
     * panel — active options and all. Protected, so it lives for the first
     * render only: every later request reads the group as it is then.
     */
    protected ?RatingGroup $drawnGroup = null;

    /**
     * The post's answers to every question, as the page that draws this read them for all its questions at once
     * (RatingVotingStateLoader::forPosts(): post id => question key => state), so each question asks nothing more.
     * Protected, as the group is: the first render draws from it, a vote and every later request read anew.
     *
     * @var array<int, array<string, RatingVotingState>>
     */
    protected array $drawnStates = [];

    /**
     * The post this copy hears votes for, fixed when it is drawn: its event
     * name must not change, nor fail, when the post it holds goes away and
     * comes back (onRatingVoted).
     */
    #[Locked]
    public int $listenPostId = 0;

    /** @param  array<int, array<string, RatingVotingState>>  $states */
    public function mount(?RatingGroup $group = null, array $states = []): void
    {
        $this->drawnGroup = $group;
        $this->drawnStates = $states;
        $this->listenPostId = (int) $this->post?->id;
    }

    /**
     * Re-sync this component when a rating vote happens for the same post +
     * group, so results stay in sync across the feed card and the open post
     * drawer / page without reloading the whole panel. The event is named for
     * the post and the group: only their copies hear it, not every question
     * on every card of the feed.
     */
    #[On('rating-voted.{listenPostId}.{groupKey}')]
    public function onRatingVoted(int $postId, string $groupKey): void
    {
        // By the post it was drawn for, so a copy whose post went away finds it again once it is back.
        if ($this->listenPostId === $postId && $this->groupKey === $groupKey) {
            $this->drawnStates = [];
            $this->post = Post::query()->published()->find($postId);
        }
    }

    public function vote(int $optionId): void
    {
        // What the page read before this vote is not what is drawn after it.
        $this->drawnStates = [];
        $this->error = $this->answerRatingQuestion($this->post?->id, $this->post, $this->groupKey, $optionId) ?? '';
    }

    public function render(
        RatingConfigurationManager $configuration,
        RatingVoteDistribution $voteDistribution,
        WaitingVoters $voters,
        WaitingVotesQuery $waitingVotes,
        ViewerRatingScales $scales,
    ): View {
        $group = $this->drawnGroup?->key === $this->groupKey
            ? $this->drawnGroup
            : $configuration->activeGroupByKey($this->groupKey);
        $selectedOptionId = null;
        $waiting = false;
        $user = auth()->user();
        $waits = $voters->waits($user);
        $canVote = $this->post !== null && ($waits ? Gate::allows('voteWhileWaiting', $this->post) : ($user === null || $user->can('vote', $this->post)));
        // Ownership must be derived from the post itself: since the vote
        // policy also fails for restricted lifecycle states, "! $canVote"
        // no longer implies "own post".
        $isOwnPost = $this->post !== null && $user !== null
            && (int) $this->post->user_id === (int) $user->id;
        // Handed by the page for the question it handed: read for this post and this group alone.
        $state = $group !== null && $group === $this->drawnGroup && $this->post !== null
            ? ($this->drawnStates[(int) $this->post->id][$this->groupKey] ?? null)
            : null;
        $this->drawnStates = [];

        if ($state !== null) {
            $scale = $state['scale'];
            $buttons = $state['options'];
            $distribution = $state['distribution'];
            $selectedOptionId = $state['selected_option_id'];
            $waiting = $state['waiting'];
            $reading = $state['reading'];
        } else {
            // The question as this viewer sees it: their scale's buttons, every answer read into them
            // (docs/rating/configurable-voting.md, "Regional scales").
            $scale = $group === null ? null : $scales->scaleOf($group, $user);
            $buttons = $group === null ? new Collection : $scales->buttonsOf($group, $user);
            $distribution = $group === null || $this->post === null
                ? []
                : $voteDistribution->forPostAndGroup($this->post, $group, $buttons);

            $waiter = $waits && $group !== null && $this->post !== null ? $voters->current($user) : null;

            if ($waiter !== null) {
                $selectedOptionId = $waitingVotes->ratingAnswers($waiter->owner, [(int) $this->post->id])[$this->post->id.':'.$group->id] ?? null;
                $waiting = $selectedOptionId !== null;
            } elseif (! $waits && $group !== null && $this->post !== null && auth()->check()) {
                $selectedOptionId = RatingVote::query()
                    ->where('user_id', auth()->id())
                    ->where('post_id', $this->post->id)
                    ->where('rating_group_id', $group->id)
                    ->value('rating_option_id');
            }

            $reading = $group === null ? [] : RatingVotingStateLoader::reading(RatingScaleLine::forGroup($group), $selectedOptionId === null ? null : (int) $selectedOptionId, $buttons);
        }

        return view($this->viewName, [
            'distribution' => $distribution,
            'group' => $group,
            'options' => $buttons,
            'reading' => $reading,
            'scale' => $scale,
            // The buttons' size follows how many there are in a regional scale the viewer sees, not the page's
            // guess from the question's own (a public property, which would win over this under its own name).
            'buttonVariant' => $scale !== null
                ? ($buttons->count() <= 2 ? 'default' : 'compact')
                : $this->variant,
            'isOwnPost' => $isOwnPost,
            'selectedOptionId' => $selectedOptionId,
            'votingDisabled' => ! $canVote,
            // The viewer's answer waits for an account: shown as theirs, never among the counts.
            'waiting' => $waiting,
        ]);
    }
}
