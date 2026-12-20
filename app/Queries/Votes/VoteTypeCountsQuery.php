<?php

namespace App\Queries\Votes;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\VoteType;
use App\Models\CommentVote;
use App\Models\PostVote;
use Illuminate\Database\Eloquent\Builder;

/**
 * A post's or a comment's up and down votes, counted in one pass over its vote rows: what its stored counters
 * are set to after a vote. A side with no votes counts nought.
 */
final class VoteTypeCountsQuery implements RawSqlPersistenceBoundary
{
    /** @return array{upvotes: int, downvotes: int} */
    public function forPost(int $postId): array
    {
        return $this->counted(PostVote::query()->where('post_id', $postId));
    }

    /** @return array{upvotes: int, downvotes: int} */
    public function forComment(int $commentId): array
    {
        return $this->counted(CommentVote::query()->where('comment_id', $commentId));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $votes
     * @return array{upvotes: int, downvotes: int}
     */
    private function counted(Builder $votes): array
    {
        $counts = $votes->toBase()
            ->select('type')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');

        return [
            'upvotes' => (int) ($counts[VoteType::Up->value] ?? 0),
            'downvotes' => (int) ($counts[VoteType::Down->value] ?? 0),
        ];
    }
}
