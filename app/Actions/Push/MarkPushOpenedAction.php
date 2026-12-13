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
    /** Renewals followed from a push's row to its device's row of now: far more than a device goes through between a push and its open. */
    private const int HOPS = 5;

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
                break;
            }
        }

        if ($opened === null) {
            return null;
        }

        // Still moving after the last try: the open is kept, and the device it now belongs to is reset after the
        // transaction, holding no lock, rather than the open going without it.
        if ($opened['resetLater'] !== null) {
            // Only a row still in use: one a renewal ended meanwhile hands its run on, so it is followed again.
            for ($hop = 0; $hop < self::HOPS; $hop++) {
                if (PushSubscription::query()->whereKey(self::current($opened['resetLater']))->whereNull('gone_at')->update(['unopened_in_row' => 0]) > 0) {
                    break;
                }
            }
        }

        return ['path' => $opened['path'], 'first' => $opened['first']];
    }

    /**
     * The subscription, then the push — the order sending and renewals take
     * them in — so the open and the reset of its device's unopened run are
     * written together, on the row the device has now: an ended row's
     * replacement, and that one's, as far as renewals replaced them, each
     * locked after the one before as the renewals took them.
     *
     * @return array{path: string, first: bool, resetLater: int|null}|false|null false when the push moved to another row meanwhile and it may be tried again
     */
    private function openOnce(int $deliveryId, bool $last): array|false|null
    {
        return DB::transaction(function () use ($deliveryId, $last): array|false|null {
            $subscriptionId = PushDelivery::query()->whereKey($deliveryId)->value('subscription_id');
            $subscription = $subscriptionId === null ? null : PushSubscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();
            $device = $subscription;

            // Only an ended row leads on: a row in use again keeps its own run, whatever it once pointed at.
            for ($hop = 0; $device !== null && $device->gone_at !== null && $device->replaced_by_id !== null && $hop < self::HOPS; $hop++) {
                $next = PushSubscription::query()->whereKey($device->replaced_by_id)->lockForUpdate()->first();

                if ($next === null) {
                    break;
                }

                $device = $next;
            }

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

            return ['path' => $delivery->url, 'first' => $first, 'resetLater' => $first && $moved ? (int) $delivery->subscription_id : null];
            // An account deleted meanwhile takes its rows in its own order: a deadlock with it is tried again.
        }, 3);
    }

    /** The row a device has now, following ended rows to their replacements, read without locks. */
    private static function current(int $subscriptionId): int
    {
        for ($hop = 0; $hop < self::HOPS; $hop++) {
            $row = PushSubscription::query()->whereKey($subscriptionId)->first(['id', 'gone_at', 'replaced_by_id']);

            if ($row === null || $row->gone_at === null || $row->replaced_by_id === null) {
                break;
            }

            $subscriptionId = (int) $row->replaced_by_id;
        }

        return $subscriptionId;
    }
}
