<?php

namespace App\Support\Studio;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Where a run of prepared votes comes within its spread
 * (docs/architecture/studio-plans.md, "When the votes come") — a comment's
 * votes after it, a post's voters after the post — as a thread really
 * gathers them: never at even steps. Most come soon, then fewer and fewer,
 * at gaps of their own: the moments are drawn as from a stream of votes
 * whose rate falls away over the spread, the last coming at e^−SKEW the rate
 * of the first, and laid over it so the first comes at its start and the
 * last at its end — the first vote after and the spread asked for are kept,
 * and read back from the votes as they were.
 *
 * Pure: the draw is fixed by what the votes are of (`$salt`) and how many
 * they are, never by the spread, so the same run comes at the same moments
 * every time it is built — built again from the votes it made, it makes
 * them again — and a longer or shorter spread only stretches it.
 */
final class StudioVoteSpread
{
    /** How steeply the votes thin out over the spread. */
    public const SKEW = 3.0;

    /**
     * Each vote's moment within the spread, in seconds from its start, in
     * the order they come: the first at 0, the last at `$spread`, none
     * before the one before.
     *
     * @param  string  $salt  what the votes are of, so another run draws other gaps
     * @return list<int>
     */
    public static function moments(int $count, int $spread, string $salt): array
    {
        if ($count < 1) {
            return [];
        }

        if ($count === 1 || $spread <= 0) {
            return array_fill(0, $count, 0);
        }

        $random = new Randomizer(new Mt19937(crc32($salt.'|'.$count)));
        $falling = 1 - exp(-self::SKEW);
        $points = [];

        for ($place = 0; $place < $count; $place++) {
            // The inverse of a rate falling as e^(−SKEW·x) over [0, 1].
            $points[] = -log(1 - $random->nextFloat() * $falling) / self::SKEW;
        }

        sort($points);
        $low = $points[0];
        $range = $points[$count - 1] - $low;
        $moments = [];

        foreach ($points as $place => $point) {
            $moments[] = match ($place) {
                0 => 0,
                $count - 1 => $spread,
                default => (int) round(($range > 0 ? ($point - $low) / $range : $place / ($count - 1)) * $spread),
            };
        }

        return $moments;
    }
}
