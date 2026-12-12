<?php

namespace App\Actions\Users;

use App\Models\User;
use App\Support\Engagement\EngagementDay;
use InvalidArgumentException;

/**
 * Keeps the time zone a member's browser names (`users.timezone`), the one
 * Engagement counts their days in (docs/architecture/engagement.md, "Days").
 * The page sends it only when it differs from the one kept, and the same zone
 * again writes nothing. A name shaped like a zone that this server's list
 * does not know yet is kept too — the page would otherwise send it on every
 * page — and the member's days are counted as if there were none until it is
 * known (EngagementDay::zoneOf()). Days already counted keep their day.
 */
final class SetMemberTimezoneAction
{
    /** @return bool whether the kept zone changed */
    public function handle(User $user, string $zone): bool
    {
        if (! EngagementDay::looksLikeZone($zone)) {
            throw new InvalidArgumentException("[{$zone}] is not a time zone.");
        }

        // Not a change to the account the member made: its updated_at stays. A deleted account keeps none, however late
        // the request that sends it arrives.
        $changed = User::query()->whereKey($user->getKey())
            ->whereNull('anonymized_at')
            ->where(fn ($query) => $query->whereNull('timezone')->orWhere('timezone', '!=', $zone))
            ->toBase()
            ->update(['timezone' => $zone]) > 0;

        if ($changed) {
            $user->forceFill(['timezone' => $zone])->syncOriginalAttribute('timezone');
        }

        return $changed;
    }
}
