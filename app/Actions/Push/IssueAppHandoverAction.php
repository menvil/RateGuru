<?php

namespace App\Actions\Push;

use App\Models\AppHandover;
use App\Models\PushSetting;
use App\Models\User;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;

/**
 * A hand-over code for the Home Screen app this browser is about to add
 * (docs/architecture/push.md, "Installing the app"): the browser's own
 * visitor token and cookie choices — never its session or sign-in — kept
 * encrypted for 30 minutes under the code's hash, for the same kind of
 * Apple device to take.
 */
final class IssueAppHandoverAction
{
    /**
     * @param  array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null}  $payload
     * @param  string|null  $device  AppHandoverCode::deviceFamily() of the browser asking
     * @return string|null the code; none where the site neither offers to be installed nor asks from the Home Screen, nor for a browser not on an Apple device
     */
    public function handle(?User $user, ?string $device, array $payload, CarbonImmutable $now): ?string
    {
        if ($device === null || (PushSetting::installingFor($user) === null && PushSetting::askingFor($user) === null)) {
            return null;
        }

        $code = AppHandoverCode::make();

        AppHandover::query()->create([
            'code_hash' => AppHandoverCode::hash($code),
            'device' => $device,
            'payload' => $payload,
            'expires_at' => $now->addMinutes(AppHandover::MINUTES),
            'created_at' => $now,
        ]);

        return $code;
    }
}
