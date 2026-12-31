<?php

namespace App\View\Components\Feed;

use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\User;
use App\Support\Feed\PostCardViewerState;
use App\Support\Rating\RatingVotingStateLoader;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\Component;

final class PostCard extends Component
{
    /** @var array<string, array{distribution: array<int, array{count: int, percent: float, label: string}>, selected_option_id: int|null, waiting: bool}> each question's answers so far and the viewer's, by its key */
    public array $ratingVotingState = [];

    /** @var array{vote: ?string, saved: bool|null, canVote: bool, waiting: bool}|array{} what the list read for this card's buttons */
    public array $viewerState = [];

    /** @var Collection<int, RatingGroup> */
    public Collection $ratingGroups;

    public bool $canDeletePost = false;

    public bool $canReportPost = false;

    public bool $canModeratePost = false;

    public bool $showNoActionsFallback = false;

    /**
     * What a list of cards reads for all of them at once — the viewer's votes, their answers, the answers so far —
     * it hands each card. A card drawn alone, outside a list, reads its own, as its voting once read it for itself.
     *
     * @param  array<string, array{distribution: array<int, array{count: int, percent: float, label: string}>, selected_option_id: int|null, waiting: bool}>  $ratingVotingState  read here for a question it lacks
     * @param  array{vote: ?string, saved: bool|null, canVote: bool, waiting: bool}|array{}  $viewerState  read here when empty
     * @param  Collection<int, RatingGroup>|null  $ratingGroups
     */
    public function __construct(
        public Post $post,
        PostCardViewerState $viewerStates,
        RatingVotingStateLoader $ratingStates,
        #[CurrentUser] ?User $viewer = null,
        public bool $selected = false,
        public bool $eagerImage = false,
        array $ratingVotingState = [],
        array $viewerState = [],
        ?Collection $ratingGroups = null,
        bool $canDeletePost = false,
        bool $canReportPost = false,
        bool $canModeratePost = false,
    ) {
        $this->ratingGroups = $ratingGroups ?? new Collection;

        if ($post->exists && $viewerState === []) {
            $viewerState = $viewerStates->forPosts(new Collection([$post]), $viewer)[$post->id] ?? [];
        }

        if ($post->exists && $this->ratingGroups->contains(fn (RatingGroup $group): bool => ! isset($ratingVotingState[$group->key]))) {
            $ratingVotingState = $ratingStates->forPosts(new Collection([$post]), $viewer, $this->ratingGroups)[$post->id] ?? [];
        }

        $this->ratingVotingState = $ratingVotingState;
        $this->viewerState = $viewerState;
        $this->canDeletePost = $canDeletePost;
        $this->canReportPost = $canReportPost;
        $this->canModeratePost = $canModeratePost;
        $this->showNoActionsFallback = ! ($canReportPost || $canDeletePost || $canModeratePost);
    }

    public function render(): View
    {
        return view('components.feed.post-card');
    }
}
