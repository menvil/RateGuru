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
    /**
     * @return array{path: string, first: bool}|null the site's own path the push leads to, and whether this was its
     *                                               first open; null when there is no such push
     */
    public function handle(int $deliveryId): ?array
    {
        $opened = DB::transaction(function () use ($deliveryId): ?array {
            $delivery = PushDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery === null) {
                return null;
            }

            $first = $delivery->opened_at === null;

            if ($first) {
                $now = CarbonImmutable::now();
                $delivery->forceFill(['opened_at' => $now, 'shown_at' => $delivery->shown_at ?? $now])->save();
            }

            return ['path' => $delivery->url, 'first' => $first, 'subscription' => (int) $delivery->subscription_id];
        });

        if ($opened === null) {
            return null;
        }

        // Only once the push's lock is let go: the subscription is never locked after a push here, the reverse of the
        // order sending and renewals take them in.
        if ($opened['first']) {
            PushSubscription::query()->whereKey($opened['subscription'])->update(['unopened_in_row' => 0]);
        }

        return ['path' => $opened['path'], 'first' => $opened['first']];
    }
}
