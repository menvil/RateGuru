<?php

namespace App\Actions\Push;

use App\Enums\PushKind;
use App\Models\AppHandover;
use App\Models\AppOpen;
use App\Models\PushAsk;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Web push's records past their keeping (docs/architecture/push.md,
 * "Retention"): the counts of asks, the pushes sent and the app's daily
 * opens after 400 days, hand-over codes a day after they ran out.
 */
final class PurgePushRecordsAction
{
    public const int KEEP_DAYS = 400;

    /** @return int the rows deleted */
    public function handle(CarbonImmutable $now): int
    {
        return self::inBatches(PushAsk::query()->where('occurred_at', '<', $now->subDays(self::KEEP_DAYS)))
            // By kind and time, as their index runs.
            + self::inBatches(PushDelivery::query()->whereIn('kind', array_map(fn (PushKind $kind): string => $kind->value, PushKind::cases()))->where('created_at', '<', $now->subDays(self::KEEP_DAYS)))
            + self::inBatches(AppOpen::query()->where('day', '<', $now->subDays(self::KEEP_DAYS)->toDateString()))
            + self::inBatches(AppHandover::query()->where('expires_at', '<', $now->subDay()))
            // A device's subscription once it ended that long ago — turned off, gone at its push service or replaced:
            // what it was sent went before it, and nothing brings it back.
            + self::inBatches(PushSubscription::query()->whereNotNull('gone_at')->where('gone_at', '<', $now->subDays(self::KEEP_DAYS)));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private static function inBatches(Builder $query): int
    {
        $deleted = 0;

        do {
            $ids = (clone $query)->orderBy('id')->limit(1000)->pluck('id')->all();
            // Deleted under the same conditions: a row that changed since it was read — a subscription brought back — stays.
            $deleted += $ids === [] ? 0 : (clone $query)->whereKey($ids)->delete();
        } while ($ids !== []);

        return $deleted;
    }
}
