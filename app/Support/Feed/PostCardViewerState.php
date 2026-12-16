<?php

namespace App\Support\Feed;

use App\Enums\VoteType;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\SavedPosts\SavedPostState;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Votes\WaitingVoters;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What a page of post cards shows the viewer about each post — their vote,
 * whether they saved it, whether they may vote — read for the whole page in
 * two queries, so no card's voting or save button asks again for its own.
 */
final class PostCardViewerState
{
    public function __construct(
        private readonly SavedPostState $savedPosts,
        private readonly WaitingVoters $voters,
        private readonly WaitingVotesQuery $waitingVotes,
        private readonly ProjectSettingsManager $settings,
    ) {}

    /**
     * The viewer's vote is the one waiting for an account while theirs waits (docs/architecture/guest-votes.md):
     * a guest's or an unconfirmed account's, who may then vote on any post but their own.
     *
     * @param  Collection<int, Post>  $posts
     * @return array<int, array{vote: ?string, saved: bool, canVote: bool, waiting: bool}>
     */
    public function forPosts(Collection $posts, ?User $viewer): array
    {
        $ids = $posts->modelKeys();

        if ($ids === []) {
            return [];
        }

        $waits = $this->voters->waits($viewer);
        $waiter = $waits ? $this->voters->current($viewer) : null;

        $votes = $waits ? ($waiter === null ? [] : $this->waitingVotes->postVotes($waiter->owner, $ids)) : ($viewer === null ? [] : PostVote::query()
            ->where('user_id', $viewer->id)
            ->whereIn('post_id', $ids)
            ->pluck('type', 'post_id')
            ->map(fn (VoteType|string $type): string => $type instanceof VoteType ? $type->value : $type)
            ->all());

        // Without saved posts no card shows a Save button: there is nothing to read.
        $saved = $this->savedPosts->forUserAndPosts($viewer, $this->settings->featureEnabled('show_saved_posts') ? $posts : []);

        return $posts->mapWithKeys(fn (Post $post): array => [(int) $post->id => [
            'vote' => $votes[$post->id] ?? null,
            'saved' => $saved->isSaved($post),
            'canVote' => $waits ? Gate::forUser($viewer)->allows('voteWhileWaiting', $post) : ($viewer === null || $viewer->can('vote', $post)),
            'waiting' => $waits && isset($votes[$post->id]),
        ]])->all();
    }
}
