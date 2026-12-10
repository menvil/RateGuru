<?php

namespace App\Support\Engagement;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use ValueError;

/**
 * Which of a person's own days a moment falls on (docs/architecture/engagement.md,
 * "Days"): Engagement counts streaks, daily limits and "today" in the time
 * zone the member's browser named (`users.timezone`), or, before a browser
 * has, in the usual zone of the country they visit from or signed up in, and
 * otherwise in UTC. A guest's facts are dated in UTC and dated again in the
 * account's zone when they become its. Analytics keeps its own UTC days
 * (`user_activity_days`); nothing here changes them.
 */
final class EngagementDay
{
    /**
     * The zone a country with several is counted in: the one most of its people live in. A country with one zone,
     * or one not listed here, takes the first PHP names for it.
     */
    private const array COUNTRY_ZONES = [
        'AR' => 'America/Argentina/Buenos_Aires',
        'AU' => 'Australia/Sydney',
        'BR' => 'America/Sao_Paulo',
        'CA' => 'America/Toronto',
        'CD' => 'Africa/Kinshasa',
        'CL' => 'America/Santiago',
        'CN' => 'Asia/Shanghai',
        'CY' => 'Asia/Nicosia',
        'DE' => 'Europe/Berlin',
        'EC' => 'America/Guayaquil',
        'ES' => 'Europe/Madrid',
        'GL' => 'America/Nuuk',
        'ID' => 'Asia/Jakarta',
        'KZ' => 'Asia/Almaty',
        'MN' => 'Asia/Ulaanbaatar',
        'MX' => 'America/Mexico_City',
        'MY' => 'Asia/Kuala_Lumpur',
        'NZ' => 'Pacific/Auckland',
        'PG' => 'Pacific/Port_Moresby',
        'PT' => 'Europe/Lisbon',
        'RU' => 'Europe/Moscow',
        'UA' => 'Europe/Kyiv',
        'US' => 'America/New_York',
        'UZ' => 'Asia/Tashkent',
    ];

    /** @var array<string, true>|null */
    private static ?array $zones = null;

    /** The day, Y-m-d, a moment falls on in a zone. */
    public static function of(CarbonImmutable $at, string $zone): string
    {
        return $at->setTimezone(self::isZone($zone) ? $zone : 'UTC')->format('Y-m-d');
    }

    /** The member's day a moment falls on. */
    public static function forUser(User $user, CarbonImmutable $at): string
    {
        return self::of($at, self::zoneOf($user));
    }

    /** The zone a member's days are counted in: their browser's, else their country's, else UTC. */
    public static function zoneOf(User $user): string
    {
        $own = $user->timezone;

        if (is_string($own) && self::isZone($own)) {
            return $own;
        }

        return self::ofCountry($user->visit_country) ?? self::ofCountry($user->signup_country) ?? 'UTC';
    }

    /** The usual zone of a country, by its two-letter code; null for none known. */
    public static function ofCountry(?string $country): ?string
    {
        if ($country === null || preg_match('/\A[A-Za-z]{2}\z/', $country) !== 1) {
            return null;
        }

        $country = strtoupper($country);
        $listed = self::COUNTRY_ZONES[$country] ?? null;

        if ($listed !== null && self::isZone($listed)) {
            return $listed;
        }

        // A code PHP does not know throws rather than returning nothing on some versions.
        try {
            $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
        } catch (ValueError) {
            return null;
        }

        return $zones[0] ?? null;
    }

    /**
     * Whether a browser's name could be a zone, known here or not: one this server's zone list does not have yet —
     * newer than its copy, say — is kept all the same, so the page stops sending it, and counts once it is known.
     */
    public static function looksLikeZone(string $zone): bool
    {
        return self::isZone($zone) || (strlen($zone) <= 64 && preg_match('#\A[A-Z][A-Za-z_]*(?:/[A-Za-z0-9_+-]+){1,2}\z#', $zone) === 1);
    }

    /** Whether a browser's name for a zone is one PHP knows, the older names browsers still send included. */
    public static function isZone(string $zone): bool
    {
        self::$zones ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);

        return isset(self::$zones[$zone]);
    }
}
