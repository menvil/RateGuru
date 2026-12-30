<?php

namespace App\Enums;

/**
 * What the way through a game is counted in: its marks, one after another.
 * A mechanic declares its own once (GameMechanic::scale()), and whoever counts
 * how far players got asks the version they played (GameVersion::scale()).
 * How a result is judged — points, matches — is another question.
 */
enum GameScale: string
{
    /** The rounds of the version, in the order of its snapshot (round_index), as many as round_count. */
    case Rounds = 'rounds';

    /** One of its marks, counted from 1. */
    public function mark(int $number): string
    {
        return match ($this) {
            self::Rounds => 'Round '.$number,
        };
    }

    /** So many of its marks. */
    public function marks(int $count): string
    {
        return match ($this) {
            self::Rounds => $count.' '.str('round')->plural($count),
        };
    }

    /** What looking at each of its marks is called. */
    public function each(): string
    {
        return match ($this) {
            self::Rounds => 'Every round',
        };
    }

    /**
     * The mark halfway along a way of so many: the middle one, or the earlier
     * of the two, as whoever answered three of six rounds is half the way.
     * Null where there is no share of the way to speak of, as of a game
     * without an end: such versions are compared mark by mark alone.
     */
    public function halfway(int $marks): ?int
    {
        return match ($this) {
            self::Rounds => $marks < 1 ? null : intdiv($marks + 1, 2),
        };
    }
}
