<?php

namespace App\Support\Privacy;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Which way a browser's measurement switch last went, noted under the
 * browser's hash for a few minutes (docs/architecture/push.md,
 * "Subscriptions"): the switch notes it before it forgets the browser, and a
 * request that read the browser's cookies before the switch — still on its
 * way — looks at it after writing the browser down, and takes back what it
 * wrote. One of the two always sees the other; both hold the browser's switch
 * lock. Nothing else is kept about the choice, which lives in the browser's
 * own cookie.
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

    /** How long a lock outlives a request that died holding it. */
    private const int LOCK_SECONDS = 10;

    /** How long a request waits for it: longer than a lock left behind can last. */
    private const int WAIT_SECONDS = 30;

    /**
     * Runs $then while no turn of this browser's switch can come between: the
     * switch, and every look at its note that forgets the browser again, hold
     * the same lock — so a look made before the switch went back on can't
     * forget what was written after. Each holds it for a few statements; one
     * that still can't take it after the wait fails rather than go on
     * unguarded.
     *
     * @template T
     *
     * @param  Closure(): T  $then
     * @return T
     *
     * @throws LockTimeoutException
     */
    public static function holding(string $browserHash, Closure $then): mixed
    {
        return Cache::lock(self::key($browserHash).':lock', self::LOCK_SECONDS)->block(self::WAIT_SECONDS, $then);
    }

    private static function key(string $browserHash): string
    {
        return 'measurement-switch:'.$browserHash;
    }
}
