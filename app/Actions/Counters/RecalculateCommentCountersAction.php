<?php

namespace App\Actions\Counters;

use App\Models\Comment;
use App\Queries\Votes\VoteTypeCountsQuery;
use Illuminate\Support\Facades\DB;

final class RecalculateCommentCountersAction
{
    public function __construct(private readonly VoteTypeCountsQuery $votes) {}

    /**
     * The comment's counters set from its votes, under its lock.
     *
     * @return array{upvotes:int,downvotes:int}
     */
    public function handle(Comment $comment): array
    {
        return DB::transaction(function () use ($comment): array {
            $lockedComment = Comment::query()
                ->whereKey($comment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            return $this->forLocked($lockedComment);
        });
    }

    /**
     * The same, for a caller that already holds the comment's lock and read the comment under it, and has
     * changed nothing on that copy: a vote writes vote rows, no column of the comment's, so the copy is the
     * row as it stands and need not be read again, nor locked again.
     *
     * @return array{upvotes:int,downvotes:int}
     */
    public function forLocked(Comment $lockedComment): array
    {
        $counts = $this->votes->forComment((int) $lockedComment->getKey());

        $lockedComment->forceFill([
            'upvotes_count' => $counts['upvotes'],
            'downvotes_count' => $counts['downvotes'],
        ])->save();

        return $counts;
    }
}
