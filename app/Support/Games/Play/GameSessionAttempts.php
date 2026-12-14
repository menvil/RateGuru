<?php

namespace App\Support\Games\Play;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * The attempts a browser's session has started, newest last, by their public
 * ids — the proof that a guest's attempt is theirs, kept across a sign-in
 * because the session keeps its data then. At most a fixed number are kept.
 */
final class GameSessionAttempts
{
    private const KEY = 'games.attempts';

    private const GRANTS = 'games.resume_grants';

    /** Minutes a grant to resume an older attempt lasts in the session. */
    public const int GRANT_MINUTES = 60;

    /** @return list<string> */
    public static function all(Session $session): array
    {
        $ids = $session->get(self::KEY, []);

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    public static function remember(Session $session, string $publicId): void
    {
        $ids = array_values(array_diff(self::all($session), [$publicId]));
        $ids[] = $publicId;
        $session->put(self::KEY, array_slice($ids, -max(1, (int) config('games.session_attempts', 20))));
    }

    public static function holds(Session $session, string $publicId): bool
    {
        return in_array($publicId, self::all($session), true);
    }

    /**
     * Lets this session resume an attempt of its own past the hours an
     * attempt is usually left after (`games.abandoned_after_hours`) — for a
     * while, as a rematch push's signed link does after proving the attempt
     * is the browser's (docs/architecture/push.md, "Duel pushes").
     */
    public static function grantResume(Session $session, string $publicId, CarbonImmutable $now): void
    {
        $grants = array_filter(self::grants($session), fn (int $until): bool => $until > $now->getTimestamp());
        // Kept in the order their links were followed, the latest last: a link followed again moves to the end.
        unset($grants[$publicId]);
        $grants[$publicId] = $now->addMinutes(self::GRANT_MINUTES)->getTimestamp();
        $session->put(self::GRANTS, array_slice($grants, -5, preserve_keys: true));
    }

    /** @return array<string, CarbonImmutable> the attempts this session may resume however long ago they were played, each with when it was let back in, the latest last */
    public static function granted(Session $session, CarbonImmutable $now): array
    {
        $granted = [];

        foreach (self::grants($session) as $publicId => $until) {
            if ($until > $now->getTimestamp()) {
                $granted[(string) $publicId] = CarbonImmutable::createFromTimestamp($until - self::GRANT_MINUTES * 60, $now->getTimezone());
            }
        }

        return $granted;
    }

    /** @return array<string, int> */
    private static function grants(Session $session): array
    {
        $grants = $session->get(self::GRANTS, []);

        return is_array($grants) ? array_map(intval(...), array_filter($grants, fn (mixed $until, mixed $id): bool => is_string($id) && is_int($until), ARRAY_FILTER_USE_BOTH)) : [];
    }
}
