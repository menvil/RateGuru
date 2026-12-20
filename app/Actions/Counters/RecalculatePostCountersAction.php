<?php

namespace App\Actions\Counters;

use App\Data\Counters\PostCounterSnapshot;
use App\Models\Post;
use App\Queries\Votes\VoteTypeCountsQuery;
use Illuminate\Support\Facades\DB;

class RecalculatePostCountersAction
{
    public function __construct(private readonly VoteTypeCountsQuery $votes) {}

    public function handle(Post $post): PostCounterSnapshot
    {
        return DB::transaction(function () use ($post) {
            // Pessimistically lock the posts row before counting. This
            // serializes concurrent voters/recalculations for the same post:
            // a second transaction blocks here until the first commits, so its
            // COUNT(*) sees the already-committed vote rows. Without this lock
            // the unlocked read-then-write loses updates under concurrency and
            // leaves persisted counters stale. When called from inside a vote
            // transaction this nests as a savepoint and the row lock is held
            // by the outer transaction until it commits.
            Post::query()
                ->whereKey($post->getKey())
                ->lockForUpdate()
                ->first();

            $counted = $this->fill($post);

            $post->save();

            return $counted;
        });
    }

    /**
     * The post's votes counted and filled in, not saved: for a caller that
     * holds the post's lock already and saves the counts with the rest of
     * what it writes to the post, in one update.
     */
    public function fill(Post $post): PostCounterSnapshot
    {
        // Both sides in one pass over the post's votes.
        $counts = $this->votes->forPost((int) $post->id);

        $post->forceFill([
            'upvotes_count' => $counts['upvotes'],
            'downvotes_count' => $counts['downvotes'],
        ]);

        return new PostCounterSnapshot(
            upvotes: $counts['upvotes'],
            downvotes: $counts['downvotes'],
        );
    }
}
