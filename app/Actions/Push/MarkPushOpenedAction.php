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
            for ($try = 0; $try < 3; $try++) {
                if (PushSubscription::query()->whereKey(self::current($opened['resetLater'], $opened['sentAt']))->whereNull('gone_at')->update(['unopened_in_row' => 0]) > 0) {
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
     * @return array{path: string, first: bool, resetLater: int|null, sentAt: CarbonImmutable|null}|false|null false when the push moved to another row meanwhile and it may be tried again
     */
    private function openOnce(int $deliveryId, bool $last): array|false|null
    {
        return DB::transaction(function () use ($deliveryId, $last): array|false|null {
            $read = PushDelivery::query()->whereKey($deliveryId)->first(['subscription_id', 'sent_at']);
            $subscription = $read === null ? null : PushSubscription::query()->whereKey($read->subscription_id)->lockForUpdate()->first();
            $device = $subscription;
            $seen = [];
            // When the device was on the row in hand: the push's sending, then each replacement's moment.
            $since = $read?->sent_at;

            // A row replaced after the device was on it leads on to the row that replaced it, however many renewals on;
            // a row the device reached after it came back into use stays its own.
            while ($device !== null && self::ledOn($device, $since) && ! isset($seen[$device->id])) {
                $seen[$device->id] = true;
                $since = $device->replaced_at;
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

            return ['path' => $delivery->url, 'first' => $first, 'resetLater' => $first && $moved ? (int) $delivery->subscription_id : null, 'sentAt' => $delivery->sent_at];
            // An account deleted meanwhile takes its rows in its own order: a deadlock with it is tried again.
        }, 3);
    }

    /** Whether the device, on this row since then, went on to its replacement: the row was replaced after. A push never sent stays put. */
    private static function ledOn(PushSubscription $row, ?CarbonImmutable $since): bool
    {
        return $row->replaced_by_id !== null && $row->replaced_at !== null && $since !== null && $since->lessThanOrEqualTo($row->replaced_at);
    }

    /** The row a device has now for a push sent then, following replacements without locks, never round in a circle. */
    private static function current(int $subscriptionId, ?CarbonImmutable $sentAt): int
    {
        $seen = [];
        $since = $sentAt;

        while (! isset($seen[$subscriptionId])) {
            $seen[$subscriptionId] = true;
            $row = PushSubscription::query()->whereKey($subscriptionId)->first(['id', 'replaced_by_id', 'replaced_at']);

            if ($row === null || ! self::ledOn($row, $since)) {
                break;
            }

            $since = $row->replaced_at;
            $subscriptionId = (int) $row->replaced_by_id;
        }

        return $subscriptionId;
    }
}
