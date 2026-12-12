<?php

namespace App\Queries\Push;

use App\Models\AppOpen;
use Carbon\CarbonImmutable;

/** Whether a person has the site installed (docs/architecture/push.md, "Installing the app"). Read-only. */
final class AppInstallQuery
{
    /** Days an app that hasn't opened still counts as there. */
    public const int KEPT_DAYS = 90;

    /** Whether the app opened lately for this account or this browser — an iPhone's Home Screen app started with Safari's place. */
    public function has(?int $userId, ?string $browserHash, CarbonImmutable $now): bool
    {
        $owners = array_values(array_filter([$userId !== null ? 'u:'.$userId : null, $browserHash !== null ? 'b:'.$browserHash : null]));

        return $owners !== [] && AppOpen::query()->whereIn('owner_key', $owners)->where('day', '>=', $now->subDays(self::KEPT_DAYS)->toDateString())->exists();
    }
}
