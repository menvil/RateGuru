<?php

namespace App\Actions\Votes;

use App\Models\WaitingVote;
use App\Queries\Users\UnconfirmedAccountsQuery;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deletes the votes that waited too long for an account
 * (docs/architecture/guest-votes.md): a guest's after the days Settings →
 * Guest votes keeps them, an account's a day after an account that never
 * confirmed would have gone itself — one that confirmed had them counted
 * then. In small batches by primary key, so a backlog never holds one long
 * lock; a run interrupted part way simply deletes what is still older.
 */
final class PurgeWaitingVotesAction
{
    private const int CHUNK = 1000;

    /** @return int the waiting votes deleted */
    public function handle(CarbonImmutable $now, int $keepDays): int
    {
        return $this->purge(fn ($query) => $query->whereNull('user_id'), $now->subDays(max(1, $keepDays)))
            + $this->purge(fn ($query) => $query->whereNotNull('user_id'), $now->subDays(UnconfirmedAccountsQuery::GRACE_DAYS + 1));
    }

    /** @param  Closure(Builder<WaitingVote>): mixed  $whose */
    private function purge(Closure $whose, CarbonImmutable $before): int
    {
        $deleted = 0;

        $expired = function () use ($whose, $before) {
            $query = WaitingVote::query()->where('created_at', '<', $before);
            $whose($query);

            return $query;
        };

        do {
            $ids = $expired()->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();

            if ($ids !== []) {
                // Asked again as it is deleted: a guest's vote taken over by an account since it was read waits on.
                $deleted += $expired()->whereKey($ids)->delete();
            }
        } while (count($ids) === self::CHUNK);

        return $deleted;
    }
}
