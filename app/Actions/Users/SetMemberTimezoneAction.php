<?php

namespace App\Actions\Users;

use App\Models\User;
use App\Support\Engagement\EngagementDay;
use InvalidArgumentException;

/**
 * Keeps the time zone a member's browser names (`users.timezone`), the one
 * Engagement counts their days in (docs/architecture/engagement.md, "Days").
 * The page sends it only when it differs from the one kept; a zone PHP does
 * not know is refused, and the same zone again writes nothing. Days already
 * counted keep the day they were counted on.
 */
final class SetMemberTimezoneAction
{
    /** @return bool whether the kept zone changed */
    public function handle(User $user, string $zone): bool
    {
        if (! EngagementDay::isZone($zone)) {
            throw new InvalidArgumentException("[{$zone}] is not a time zone.");
        }

        // Not a change to the account the member made: its updated_at stays.
        $changed = User::query()->whereKey($user->getKey())
            ->where(fn ($query) => $query->whereNull('timezone')->orWhere('timezone', '!=', $zone))
            ->toBase()
            ->update(['timezone' => $zone]) > 0;

        if ($changed) {
            $user->forceFill(['timezone' => $zone])->syncOriginalAttribute('timezone');
        }

        return $changed;
    }
}
