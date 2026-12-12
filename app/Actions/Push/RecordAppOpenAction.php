<?php

namespace App\Actions\Push;

use App\Enums\InstallPlatform;
use App\Models\AppOpen;
use Carbon\CarbonImmutable;

/**
 * The installed app opened today (docs/architecture/push.md, "Installing the
 * app"): one row a person a day on each kind of device, the account's or
 * else the browser's — nothing for a browser that doesn't let the site
 * measure.
 */
final class RecordAppOpenAction
{
    public function handle(?int $userId, ?string $browserHash, InstallPlatform $platform, CarbonImmutable $now): void
    {
        $owner = $userId !== null ? 'u:'.$userId : ($browserHash !== null ? 'b:'.$browserHash : null);

        if ($owner === null) {
            return;
        }

        AppOpen::query()->insertOrIgnore([
            'day' => $now->toDateString(),
            'owner_key' => $owner,
            'platform' => $platform->value,
            'created_at' => $now,
        ]);
    }
}
