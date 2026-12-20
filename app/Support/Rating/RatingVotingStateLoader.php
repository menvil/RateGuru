<?php

namespace App\Support\Rating;

use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Rating\RatingVoteCountsQuery;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Votes\WaitingVoters;
use Illuminate\Database\Eloquent\Collection;

final class RatingVotingStateLoader
{
    public function __construct(
        private readonly RatingConfigurationManager $configuration,
        private readonly RatingVoteDistribution $distribution,
        private readonly RatingVoteCountsQuery $voteCounts,
        private readonly WaitingVoters $voters,
        private readonly WaitingVotesQuery $waitingVotes,
    ) {}

    /**
     * @param  Collection<int, Post>  $posts
     * @param  Collection<int, RatingGroup>|null  $groups
     * @return array<int, array<string, array{
     *     distribution: array<int, array{count: int, percent: float, label: string}>,
     *     selected_option_id: int|null,
     *     waiting: bool
     * }>>
     */
    public function forPosts(Collection $posts, ?User $user, ?Collection $groups = null): array
    {
        if ($posts->isEmpty()) {
            return [];
        }

        $groups ??= $this->configuration->activeGroups();
        $postIds = $posts->modelKeys();
        $groupIds = $groups->modelKeys();
        $counts = $this->voteCounts->forPostsAndGroups($postIds, $groupIds);
        // The viewer's answers are the ones waiting for an account while theirs wait (docs/architecture/guest-votes.md).
        $waiter = $this->voters->waits($user) ? $this->voters->current($user) : null;
        $waiting = $waiter === null ? [] : $this->waitingVotes->ratingAnswers($waiter->owner, $postIds);
        $selected = $user === null || $this->voters->waits($user)
            ? collect()
            : RatingVote::query()
                ->where('user_id', $user->id)
                ->whereIn('post_id', $postIds)
                ->whereIn('rating_group_id', $groupIds)
                ->get()
                ->keyBy(fn (RatingVote $vote): string => "{$vote->post_id}:{$vote->rating_group_id}");
        $states = [];
        $lines = [];

        foreach ($posts as $post) {
            foreach ($groups as $group) {
                $groupCounts = collect($counts[$post->id][$group->id] ?? [])
                    ->mapWithKeys(fn ($row): array => [(int) $row->rating_option_id => (int) $row->aggregate])
                    ->all();
                $distribution = [];
                // Votes cast in a regional scale are read in the question's own answers, shared by how they overlap.
                $results = ($lines[$group->id] ??= RatingScaleLine::forGroup($group))
                    ->results($groupCounts, $group->options->modelKeys());

                foreach ($results as $optionId => $result) {
                    $distribution[$optionId] = [
                        'count' => $result['count'],
                        'percent' => $result['percent'],
                        'label' => $this->distribution->label($result['count'], $result['percent']),
                    ];
                }

                $states[$post->id][$group->key] = [
                    'distribution' => $distribution,
                    'selected_option_id' => $waiting["{$post->id}:{$group->id}"] ?? $selected->get("{$post->id}:{$group->id}")?->rating_option_id,
                    'waiting' => isset($waiting["{$post->id}:{$group->id}"]),
                ];
            }
        }

        return $states;
    }
}
