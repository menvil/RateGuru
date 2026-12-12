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
 * encrypted for 30 minutes under the code's hash.
 */
final class IssueAppHandoverAction
{
    /**
     * @param  array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null}  $payload
     * @return string|null the code; none where the site neither offers to be installed nor asks from the Home Screen
     */
    public function handle(?User $user, array $payload, CarbonImmutable $now): ?string
    {
        if (PushSetting::installingFor($user) === null && PushSetting::askingFor($user) === null) {
            return null;
        }

        $code = AppHandoverCode::make();

        AppHandover::query()->create([
            'code_hash' => AppHandoverCode::hash($code),
            'payload' => $payload,
            'expires_at' => $now->addMinutes(AppHandover::MINUTES),
            'created_at' => $now,
        ]);

        return $code;
    }
}
