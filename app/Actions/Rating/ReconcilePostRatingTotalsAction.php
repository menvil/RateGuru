<?php

namespace App\Actions\Rating;

use App\Models\Post;
use App\Queries\Rating\RatingVoteCountsQuery;
use Illuminate\Support\Facades\DB;

/**
 * Some posts' stored answer totals checked against their votes counted again
 * (ratings:rebuild-totals, docs/rating/configurable-voting.md, "Stored
 * totals"), and written again where they differ. A post that seems to differ
 * is asked again under its row's lock — the one every write of its answers
 * takes, posts in ascending id as the purge of an account takes them — so an
 * answer being given meanwhile is never taken for a difference, and a total
 * is never written from a count that answer has just changed.
 */
final class ReconcilePostRatingTotalsAction
{
    public function __construct(
        private readonly RatingVoteCountsQuery $counts,
        private readonly RefreshPostRatingTotalsAction $totals,
    ) {}

    /**
     * @param  list<int>  $postIds
     * @param  bool  $repair  false to only report the posts that differ, writing nothing
     * @return list<int> the posts whose totals differed from their votes, in ascending id — written again when repairing
     */
    public function handle(array $postIds, bool $repair = true): array
    {
        $suspects = $this->counts->differingPosts($postIds);

        if ($suspects === []) {
            return [];
        }

        return DB::transaction(function () use ($suspects, $repair): array {
            // A post deleted since is gone with its totals (PostGraphDeletionService).
            $locked = array_values(Post::withTrashed()
                ->whereKey($suspects)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all());
            $differing = $this->counts->differingPosts($locked);

            if ($repair && $differing !== []) {
                $this->totals->forPosts($differing);
            }

            return $differing;
        });
    }
}
