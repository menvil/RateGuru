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
        // A renewal may move the push to its device's new row before the locks are taken: tried again then, afresh.
        for ($try = 1; ; $try++) {
            $opened = $this->openOnce($deliveryId, $try >= 3);

            if ($opened !== false) {
                return $opened;
            }
        }
    }

    /**
     * The subscription, then the push — the order sending and renewals take
     * them in — so the open and the reset of its device's unopened run are
     * written together, on the row the device has now.
     *
     * @return array{path: string, first: bool}|false|null false when the push moved to another row meanwhile and it may be tried again
     */
    private function openOnce(int $deliveryId, bool $last): array|false|null
    {
        return DB::transaction(function () use ($deliveryId, $last): array|false|null {
            $subscriptionId = PushDelivery::query()->whereKey($deliveryId)->value('subscription_id');
            $subscription = $subscriptionId === null ? null : PushSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();
            // A push sent to a row a renewal has since replaced: the device's unopened run is the replacement's — locked
            // after the old row, as the renewal takes them.
            $device = $subscription?->replaced_by_id === null ? $subscription : PushSubscription::query()->whereKey($subscription->replaced_by_id)->lockForUpdate()->first();
            $delivery = PushDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery === null) {
                return null;
            }

            $moved = $subscription === null || (int) $delivery->subscription_id !== (int) $subscription->id;

            if ($moved && ! $last) {
                return false;
            }

            $first = $delivery->opened_at === null;

            if ($first) {
                $now = CarbonImmutable::now();
                $delivery->forceFill(['opened_at' => $now, 'shown_at' => $delivery->shown_at ?? $now])->save();

                if (! $moved) {
                    $device?->forceFill(['unopened_in_row' => 0])->save();
                }
            }

            return ['path' => $delivery->url, 'first' => $first];
        });
    }
}
