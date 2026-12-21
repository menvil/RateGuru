<?php

namespace App\Actions\Rating;

use App\Models\PostRatingTotal;
use App\Queries\Rating\RatingVoteCountsQuery;

/**
 * Writes the stored totals of posts' answers (post_rating_totals,
 * docs/rating/configurable-voting.md, "Stored totals") again from their
 * votes: the rows deleted, then the votes counted into them by one
 * INSERT … SELECT (RatingVoteCountsQuery::counted()). Never an increment:
 * what is written is the votes as they are, so a total cannot drift from them.
 *
 * Runs in the caller's transaction — the one that changed the votes — with
 * the posts' rows already locked, the lock every write of a post's answers
 * takes, so no other answer to the post comes between the count and the rows
 * written.
 */
final class RefreshPostRatingTotalsAction
{
    /** How many posts one INSERT … SELECT counts. */
    private const int POSTS_AT_ONCE = 500;

    public function __construct(private readonly RatingVoteCountsQuery $counts) {}

    /** One question's totals on one post, after an answer to it was given or changed. */
    public function forPostAndGroup(int $postId, int $groupId): void
    {
        PostRatingTotal::query()->where('post_id', $postId)->where('rating_group_id', $groupId)->delete();
        PostRatingTotal::query()->insertUsing(RatingVoteCountsQuery::COLUMNS, $this->counts->counted([$postId], [$groupId]));
    }

    /**
     * Every question's totals on these posts, after their answers were removed or written in bulk.
     *
     * @param  list<int>  $postIds
     */
    public function forPosts(array $postIds): void
    {
        foreach (array_chunk(array_values(array_unique($postIds)), self::POSTS_AT_ONCE) as $chunk) {
            PostRatingTotal::query()->whereIn('post_id', $chunk)->delete();
            PostRatingTotal::query()->insertUsing(RatingVoteCountsQuery::COLUMNS, $this->counts->counted($chunk));
        }
    }
}
