<?php

namespace App\Support\Privacy;

use Illuminate\Support\Facades\Cache;

/**
 * Which way a browser's measurement switch last went, noted under the
 * browser's hash for a few minutes (docs/architecture/push.md, "Installing
 * the app"): the switch notes it before it forgets the browser, and a request
 * that read the browser's cookies before the switch — still on its way —
 * looks at it after writing the browser down, and takes back what it wrote.
 * One of the two always sees the other. Nothing else is kept about the
 * choice, which lives in the browser's own cookie.
 */
final class MeasurementSwitchNote
{
    /**
     * Longer than a request already on its way can still run — php-fpm ends
     * one after 120 seconds, in staging's pool (infrastructure/config/php-fpm)
     * and in the one install-bootstrap-services writes — and counted from
     * when it is noted. Short all the same: a note the browser never
     * heard back about, or one made in the Home Screen app sharing its
     * token, refuses the browser's hand-over codes meanwhile.
     */
    public const int SECONDS = 300;

    public static function note(string $browserHash, bool $measuring): void
    {
        Cache::put(self::key($browserHash), $measuring ? 'on' : 'off', self::SECONDS);
    }

    /** Whether the switch was last turned on, off, or — null — not touched in the last few minutes. */
    public static function measuring(string $browserHash): ?bool
    {
        $noted = Cache::get(self::key($browserHash));

        return $noted === null ? null : $noted === 'on';
    }

    public static function turnedOff(string $browserHash): bool
    {
        return self::measuring($browserHash) === false;
    }

    private static function key(string $browserHash): string
    {
        return 'measurement-switch:'.$browserHash;
    }
}
