<?php

namespace App\Queries\Push;

use App\Enums\InstallPlatform;
use App\Models\AppOpen;
use Carbon\CarbonImmutable;

/** Whether a person has the site installed on a kind of device (docs/architecture/push.md, "Installing the app"). Read-only. */
final class AppInstallQuery
{
    /** Days an app that hasn't opened still counts as there. */
    public const int KEPT_DAYS = 90;

    /**
     * Whether the app opened lately on this kind of device for this account
     * or this browser — an iPhone's Home Screen app started with Safari's
     * place. An app on a computer is no app on a phone.
     */
    public function has(?int $userId, ?string $browserHash, InstallPlatform $platform, CarbonImmutable $now): bool
    {
        $owners = array_values(array_filter([$userId !== null ? 'u:'.$userId : null, $browserHash !== null ? 'b:'.$browserHash : null]));

        return $owners !== [] && AppOpen::query()->whereIn('owner_key', $owners)->where('platform', $platform)
            ->where('day', '>=', $now->subDays(self::KEPT_DAYS)->toDateString())->exists();
    }
}
