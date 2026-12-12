<?php

namespace App\Actions\Push;

use App\Models\PushAsk;
use Carbon\CarbonImmutable;

/**
 * Web push's records past their keeping (docs/architecture/push.md,
 * "Retention"): the counts of asks after 400 days.
 */
final class PurgePushRecordsAction
{
    public const int KEEP_DAYS = 400;

    /** @return int the rows deleted */
    public function handle(CarbonImmutable $now): int
    {
        $deleted = 0;

        do {
            $ids = PushAsk::query()->where('occurred_at', '<', $now->subDays(self::KEEP_DAYS))->orderBy('id')->limit(1000)->pluck('id')->all();
            $deleted += $ids === [] ? 0 : PushAsk::query()->whereKey($ids)->delete();
        } while ($ids !== []);

        return $deleted;
    }
}
