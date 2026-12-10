<?php

namespace App\Actions\Push;

use App\Models\PushDelivery;
use App\Models\PushSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * That a person opened a push (docs/architecture/push.md, "Receipts"): the
 * first time only. An opened push was shown too, whether or not its device
 * said so — iOS often doesn't — and it ends its subscription's run of pushes
 * left unopened.
 */
final class MarkPushOpenedAction
{
    /** @return string|null the site's own path the push leads to; null when there is no such push */
    public function handle(int $deliveryId): ?string
    {
        return DB::transaction(function () use ($deliveryId): ?string {
            $delivery = PushDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery === null) {
                return null;
            }

            if ($delivery->opened_at === null) {
                $now = CarbonImmutable::now();
                $delivery->forceFill(['opened_at' => $now, 'shown_at' => $delivery->shown_at ?? $now])->save();
                PushSubscription::query()->whereKey($delivery->subscription_id)->update(['unopened_in_row' => 0]);
            }

            return $delivery->url;
        });
    }
}
