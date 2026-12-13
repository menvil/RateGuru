<?php

namespace App\Actions\Push;

use App\Enums\PushGoneReason;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A device tied to a member (docs/architecture/push.md, "The Notifications
 * page"), however it came to them — subscribed, seen, or signed in on: it
 * takes the member's choices — the kinds they turned off and their rest —
 * from their device seen last, so one member's choices stay one set across
 * their devices, and the account keeps within its devices, the ones seen
 * longest ago retired, never this one. All of it or none. A row its
 * browser renewed meanwhile ties the row that took its place.
 */
final class TiePushDeviceToMemberAction
{
    public function handle(PushSubscription $device, User $member, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($device, $member, $now): void {
            // One tie or choice of the member's at a time: two devices tied at once both count against the limit, and
            // the choices copied are the ones the member holds now (SetPushChoicesAction takes the same lock).
            User::query()->whereKey($member->getKey())->lockForUpdate()->first();
            $current = self::current((int) $device->id);

            if ($current === null) {
                return;
            }

            // Tied meanwhile by another request: its choices stand, only the limit is kept.
            if ($current->user_id !== (int) $member->getKey()) {
                $model = PushSubscription::query()->active()->where('user_id', $member->getKey())->whereKeyNot($current->id)
                    ->orderByDesc('last_seen_at')->orderByDesc('id')->first();

                PushSubscription::query()->whereKey($current->id)->update([
                    'user_id' => $member->getKey(),
                    ...($model === null ? [] : [
                        'kinds_off' => $model->kinds_off === null || $model->kinds_off === [] ? null : json_encode($model->kinds_off, JSON_THROW_ON_ERROR),
                        'paused_until' => $model->paused_until,
                        'choices_set_at' => $model->choices_set_at,
                    ]),
                ]);
            }

            $this->keepWithinLimit((int) $member->getKey(), (int) $current->id, $now);
            // Tried again when it meets an account's deletion: that one clears links from the replacement back, the
            // other way round to here.
        }, 3);
    }

    /**
     * The device's row of now, locked: the row itself while in use, or what
     * took its place when its browser renewed it — however many renewals on,
     * and never round in a circle. A row leads on only while that renewal is
     * what ended it; one ended any other way leaves nothing to tie.
     */
    private static function current(int $id): ?PushSubscription
    {
        $passed = [];

        for ($row = PushSubscription::query()->whereKey($id)->lockForUpdate()->first(); $row !== null && ! isset($passed[$row->id]);) {
            if ($row->gone_at === null) {
                return $row;
            }

            if ($row->replaced_by_id === null) {
                return null;
            }

            $passed[$row->id] = true;
            $row = PushSubscription::query()->whereKey($row->replaced_by_id)->lockForUpdate()->first();
        }

        return null;
    }

    /** The account keeps within its devices: the newest the limit leaves room for beside this one; any other active one is retired. */
    public function keepWithinLimit(int $userId, int $keep, CarbonImmutable $now): void
    {
        $active = fn () => PushSubscription::query()->active()->where('user_id', $userId)->whereKeyNot($keep);
        $newest = $active()->orderByDesc('last_seen_at')->orderByDesc('id')->limit(max(1, (int) config('push.subscriptions_per_account')) - 1)->pluck('id')->all();

        $active()->whereKeyNot($newest)->update(['gone_at' => $now, 'gone_reason' => PushGoneReason::Replaced]);
    }
}
