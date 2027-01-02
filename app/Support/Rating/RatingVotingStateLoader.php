<?php

namespace App\Support\Rating;

use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Rating\RatingVoteCountsQuery;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Votes\WaitingVoters;
use Illuminate\Database\Eloquent\Collection;

/**
 * Every question's answers on posts, read for all of them at once: a list's cards, and the questions of the post page
 * and the panel, each handed its own (RatingVoting).
 *
 * @phpstan-type RatingVotingState array{
 *     distribution: array<int, array{count: int, percent: float, label: string}>,
 *     selected_option_id: int|null,
 *     waiting: bool,
 *     options: Collection<int, RatingOption>,
 *     reading: list<string>,
 *     scale: RatingScale|null
 * }
 */
final class RatingVotingStateLoader
{
    public function __construct(
        private readonly RatingConfigurationManager $configuration,
        private readonly RatingVoteDistribution $distribution,
        private readonly RatingVoteCountsQuery $voteCounts,
        private readonly WaitingVoters $voters,
        private readonly WaitingVotesQuery $waitingVotes,
        private readonly ViewerRatingScales $scales,
    ) {}

    /**
     * @param  Collection<int, Post>  $posts
     * @param  Collection<int, RatingGroup>|null  $groups
     *                                                     Each question is read in the scale the viewer sees (ViewerRatingScales): its buttons, the answers shared
     *                                                     into them, and the viewer's own answer — the option pressed, and, when that was in another scale, the
     *                                                     buttons it reads as ("≈ C or D").
     * @return array<int, array<string, RatingVotingState>> post id => question key => its state
     */
    public function forPosts(Collection $posts, ?User $user, ?Collection $groups = null): array
    {
        if ($posts->isEmpty()) {
            return [];
        }

        $groups ??= $this->configuration->activeGroups();
        $postIds = array_values(array_map(intval(...), $posts->modelKeys()));
        $groupIds = array_values(array_map(intval(...), $groups->modelKeys()));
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
        $views = [];

        foreach ($groups as $group) {
            $views[$group->id] = ['scale' => $this->scales->scaleOf($group, $user), 'options' => $this->scales->buttonsOf($group, $user)];
        }

        foreach ($posts as $post) {
            foreach ($groups as $group) {
                $groupCounts = collect($counts[$post->id][$group->id] ?? [])
                    ->mapWithKeys(fn ($row): array => [(int) $row->rating_option_id => (int) $row->aggregate])
                    ->all();
                $distribution = [];
                // Votes cast in a regional scale are read in the question's own answers, shared by how they overlap.
                $line = $lines[$group->id] ??= RatingScaleLine::forGroup($group);
                $buttons = $views[$group->id]['options'];
                $results = $line->results($groupCounts, array_values(array_map(intval(...), $buttons->modelKeys())));

                foreach ($results as $optionId => $result) {
                    $distribution[$optionId] = [
                        'count' => $result['count'],
                        'percent' => $result['percent'],
                        'label' => $this->distribution->label($result['count'], $result['percent']),
                    ];
                }

                $chosen = $waiting["{$post->id}:{$group->id}"] ?? $selected->get("{$post->id}:{$group->id}")?->rating_option_id;

                $states[$post->id][$group->key] = [
                    'distribution' => $distribution,
                    'selected_option_id' => $chosen,
                    'waiting' => isset($waiting["{$post->id}:{$group->id}"]),
                    'options' => $buttons,
                    'reading' => self::reading($line, $chosen === null ? null : (int) $chosen, $buttons),
                    'scale' => $views[$group->id]['scale'],
                ];
            }
        }

        return $states;
    }

    /**
     * The buttons an answer given in another scale reads as, by their words: none for an answer among them.
     *
     * @param  Collection<int, RatingOption>  $buttons
     * @return list<string>
     */
    public static function reading(RatingScaleLine $line, ?int $chosen, Collection $buttons): array
    {
        if ($chosen === null || $buttons->contains('id', $chosen)) {
            return [];
        }

        $labels = $buttons->mapWithKeys(fn (RatingOption $option): array => [(int) $option->id => $option->translatedLabel()]);

        return array_map(fn (int $id): string => (string) $labels[$id], $line->reading($chosen, array_values(array_map(intval(...), $buttons->modelKeys()))));
    }
}
