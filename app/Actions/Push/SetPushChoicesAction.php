<?php

namespace App\Actions\Push;

use App\Enums\PushGoneReason;
use App\Enums\PushKind;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a person chooses to get (docs/architecture/push.md, "Subscriptions"):
 * the kinds they turn off, a rest of seven days, or no more pushes on this
 * device. A guest's choices are the device's; a member's follow them to
 * every device they are signed in on — all but turning one device off.
 */
final class SetPushChoicesAction
{
    public const int PAUSE_DAYS = 7;

    public function toggle(PushSubscription $subscription, ?User $user, PushKind $kind): void
    {
        DB::transaction(function () use ($subscription, $user, $kind): void {
            // A member's choices change one at a time, and never while a device is being tied to them (TiePushDeviceToMemberAction).
            $this->lockMember($user);
            $locked = PushSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            // What this device shows is what is changed: the kind turned off where it was on, on where it was off —
            // on each of a member's devices in its own list, which keeps every other choice there as it is.
            $turningOff = ! in_array($kind->value, $locked->kinds_off ?? [], true);

            foreach ($this->devices($locked, $user)->orderBy('id')->lockForUpdate()->get() as $device) {
                $off = array_values(array_diff($device->kinds_off ?? [], [$kind->value]));

                if ($turningOff) {
                    $off[] = $kind->value;
                }

                PushSubscription::query()->whereKey($device->id)->update(['kinds_off' => $off === [] ? null : json_encode($off, JSON_THROW_ON_ERROR), 'choices_set_at' => CarbonImmutable::now()]);
            }
        });
    }

    public function pause(PushSubscription $subscription, ?User $user, bool $resting): void
    {
        DB::transaction(function () use ($subscription, $user, $resting): void {
            $this->lockMember($user);
            // Read again under its lock: a sign-out meanwhile makes it this device's choice alone.
            $locked = PushSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $this->devices($locked, $user)->update(['paused_until' => $resting ? $now->addDays(self::PAUSE_DAYS) : null, 'choices_set_at' => $now]);
        });
    }

    private function lockMember(?User $user): void
    {
        if ($user !== null) {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
        }
    }

    public function turnOff(PushSubscription $subscription): void
    {
        PushSubscription::query()->whereKey($subscription->id)->whereNull('gone_at')
            ->update(['gone_at' => CarbonImmutable::now(), 'gone_reason' => PushGoneReason::Unsubscribed]);
    }

    /**
     * This device, and every other of a member's — those a renewal could
     * still bring back too, so one comes back with the member's choices of
     * now.
     *
     * @return Builder<PushSubscription>
     */
    private function devices(PushSubscription $subscription, ?User $user)
    {
        return $user !== null && $subscription->user_id === (int) $user->getKey()
            ? PushSubscription::query()->renewable()->where('user_id', $user->getKey())
            : PushSubscription::query()->whereKey($subscription->id);
    }
}
