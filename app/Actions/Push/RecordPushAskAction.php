<?php

namespace App\Actions\Push;

use App\Enums\PushAskMoment;
use App\Enums\PushAskStep;
use App\Models\PushAsk;
use App\Models\PushSetting;
use App\Models\User;
use App\Support\Push\PushDevice;
use Carbon\CarbonImmutable;

/**
 * One step of one time the site asked a person to turn notifications on,
 * kept as a count by moment, step and device (docs/architecture/push.md,
 * "Asking"): nothing about who.
 */
final class RecordPushAskAction
{
    public function handle(?User $user, PushAskMoment $moment, PushAskStep $step, string $userAgent): void
    {
        // Counted only where the site asks this person: nobody else's script fills the counts.
        if (PushSetting::askingFor($user) === null) {
            return;
        }

        $device = PushDevice::of($userAgent);

        PushAsk::query()->create([
            'occurred_at' => CarbonImmutable::now(),
            'moment' => $moment,
            'step' => $step,
            'platform' => $device['platform'],
            'browser' => $device['browser'],
        ]);
    }
}
