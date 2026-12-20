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
     * @return array{path: string, kind: string, locale: string, first: bool}|null the site's own path the push leads
     *                                                                             to, its kind, the language it was
     *                                                                             written in, and whether this was
     *                                                                             its first open; null when there is
     *                                                                             no such push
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

        // Still moving after the last try: the open is kept, and the device's row of now is reset after the
        // transaction, holding no lock, rather than the open going without it.
        if ($opened['resetLater']) {
            // Only a row still in use: one a renewal ended meanwhile hands its run on, so it is followed again.
            for ($try = 0; $try < 3; $try++) {
                $row = self::current($deliveryId);

                if ($row === null || PushSubscription::query()->whereKey($row)->whereNull('gone_at')->update(['unopened_in_row' => 0]) > 0) {
                    break;
                }
            }
        }

        return ['path' => $opened['path'], 'kind' => $opened['kind'], 'locale' => $opened['locale'], 'first' => $opened['first']];
    }

    /**
     * The subscription, then the push — the order sending and renewals take
     * them in — so the open and the reset of its device's unopened run are
     * written together, on the row the device has now: a renewal moves every
     * push of a device to its new row, and a row a renewal ended leads on to
     * the row that replaced it, as long as that is what ended it — each
     * locked after the one before, as the renewals took them.
     *
     * @return array{path: string, first: bool, kind: string, locale: string, resetLater: bool}|false|null false when the push moved past the rows locked and it may be tried again
     */
    private function openOnce(int $deliveryId, bool $last): array|false|null
    {
        return DB::transaction(function () use ($deliveryId, $last): array|false|null {
            $read = PushDelivery::query()->whereKey($deliveryId)->value('subscription_id');
            $device = $read === null ? null : PushSubscription::query()->whereKey($read)->lockForUpdate()->first();
            $locked = [];

            while ($device !== null) {
                $locked[$device->id] = true;
                $next = self::leadsOn($device) && ! isset($locked[(int) $device->replaced_by_id])
                    ? PushSubscription::query()->whereKey($device->replaced_by_id)->lockForUpdate()->first()
                    : null;

                if ($next === null) {
                    break;
                }

                $device = $next;
            }

            $delivery = PushDelivery::query()->whereKey($deliveryId)->lockForUpdate()->first();

            if ($delivery === null) {
                return null;
            }

            $moved = $device === null || ! isset($locked[(int) $delivery->subscription_id]);

            if ($moved && ! $last) {
                return false;
            }

            $first = $delivery->opened_at === null;

            if ($first) {
                $now = CarbonImmutable::now();
                $delivery->forceFill(['opened_at' => $now, 'shown_at' => $delivery->shown_at ?? $now])->save();

                if (! $moved) {
                    $device->forceFill(['unopened_in_row' => 0])->save();
                }
            }

            return ['path' => $delivery->url, 'kind' => $delivery->kind->value, 'locale' => $delivery->locale, 'first' => $first, 'resetLater' => $first && $moved];
            // An account deleted meanwhile takes its rows in its own order: a deadlock with it is tried again.
        }, 3);
    }

    /** Whether a renewal that replaced the row is what ended it: brought back into use, a row is its device's own again. */
    private static function leadsOn(PushSubscription $row): bool
    {
        return $row->gone_at !== null && $row->replaced_by_id !== null;
    }

    /** The row the push's device has now, following replacements without locks, never round in a circle. */
    private static function current(int $deliveryId): ?int
    {
        $id = PushDelivery::query()->whereKey($deliveryId)->value('subscription_id');
        $seen = [];

        while ($id !== null && ! isset($seen[(int) $id])) {
            $seen[(int) $id] = true;
            $row = PushSubscription::query()->whereKey($id)->first(['id', 'gone_at', 'replaced_by_id']);

            if ($row === null || ! self::leadsOn($row) || isset($seen[(int) $row->replaced_by_id])) {
                break;
            }

            $id = $row->replaced_by_id;
        }

        return $id === null ? null : (int) $id;
    }
}
