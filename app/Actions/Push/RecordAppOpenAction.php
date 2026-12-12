<?php

namespace App\Actions\Push;

use App\Enums\InstallPlatform;
use App\Enums\PushPlatform;
use App\Models\AppOpen;
use App\Support\Push\PushDevice;
use Carbon\CarbonImmutable;

/**
 * The installed app opened today (docs/architecture/push.md, "Installing the
 * app"): one row a person a day, the account's or else the browser's —
 * nothing for a browser that doesn't let the site measure.
 */
final class RecordAppOpenAction
{
    public function handle(?int $userId, ?string $browserHash, string $userAgent, CarbonImmutable $now): void
    {
        $owner = $userId !== null ? 'u:'.$userId : ($browserHash !== null ? 'b:'.$browserHash : null);

        if ($owner === null) {
            return;
        }

        AppOpen::query()->insertOrIgnore([
            'day' => $now->toDateString(),
            'owner_key' => $owner,
            'platform' => self::platform(PushDevice::of($userAgent)['platform'])->value,
            'created_at' => $now,
        ]);
    }

    public static function platform(PushPlatform $platform): InstallPlatform
    {
        return match ($platform) {
            PushPlatform::Android => InstallPlatform::Android,
            PushPlatform::Ios => InstallPlatform::Iphone,
            default => InstallPlatform::Computer,
        };
    }
}
