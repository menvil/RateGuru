<?php

namespace App\Filament\Support;

use DateTimeZone;

/**
 * The time zone an administrator reads and gives dates in on Content
 * Studio's screens: the one their browser says it is in, once a page has
 * said it (remember()), kept in the session; the application's own
 * (`app.timezone`, UTC) until then, and for anything that is no zone.
 *
 * Only what is shown and typed moves with it: every date is stored, compared
 * and run in UTC as before.
 */
final class AdminTimeZone
{
    /** Where the session keeps it. */
    public const SESSION = 'rg-admin-time-zone';

    /** What a page says once it took another zone, for the parts of it drawn by others to draw themselves again. */
    public const EVENT = 'rg-admin-time-zone-set';

    public static function current(): string
    {
        $zone = session(self::SESSION);

        return is_string($zone) && self::isZone($zone) ? $zone : (string) config('app.timezone');
    }

    /** Takes the zone the browser says, when it is one; whether it is another than the one in use. */
    public static function remember(mixed $zone): bool
    {
        if (! is_string($zone) || ! self::isZone($zone) || $zone === self::current()) {
            return false;
        }

        session()->put(self::SESSION, $zone);

        return true;
    }

    private static function isZone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(), true) || $zone === 'UTC';
    }
}
