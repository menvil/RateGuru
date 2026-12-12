<?php

namespace App\Actions\Engagement;

use App\Models\EngagementFact;
use Carbon\CarbonImmutable;

/**
 * Deletes the facts a guest's browser gathered that no account took within
 * the days Settings → Guest votes keeps a guest's waiting votes
 * (docs/architecture/engagement.md, "Guests"): a guest's games are kept as
 * long as their votes are. An account's facts are never touched. In small
 * batches by primary key, so a backlog never holds one long lock.
 */
final class PurgeGuestEngagementFactsAction
{
    private const int CHUNK = 1000;

    /** @return int the facts deleted */
    public function handle(CarbonImmutable $now, int $keepDays): int
    {
        $before = $now->subDays(max(1, $keepDays))->utc();
        $deleted = 0;

        $expired = fn () => EngagementFact::query()->whereNull('user_id')->where('occurred_at', '<', $before);

        do {
            $ids = $expired()->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();

            if ($ids !== []) {
                // Asked again as it is deleted: a fact an account took since it was read stays.
                $deleted += $expired()->whereKey($ids)->delete();
            }
        } while (count($ids) === self::CHUNK);

        return $deleted;
    }
}
