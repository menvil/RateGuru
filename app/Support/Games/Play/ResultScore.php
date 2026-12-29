<?php

namespace App\Support\Games\Play;

use App\Support\Locale\LocalNumber;

/**
 * A result's numbers as the player reads them, the same on every screen:
 * the matches out of the rounds that score — with the crowd where only the
 * crowd decides them, right otherwise — and the points after them where a
 * round is worth more than one. A game's Full Result and a title won in a
 * Duel read the whole line; a result kept locked from a guest, the matches
 * alone. Each number as the language it is read in writes it.
 */
final class ResultScore
{
    public static function matches(int $matches, int $scored, bool $byCrowd, ?string $locale = null): string
    {
        return __($byCrowd ? 'games.play.matched_crowd' : 'games.play.matched_right', ['matches' => LocalNumber::format($matches, $locale), 'total' => LocalNumber::format($scored, $locale)], $locale);
    }

    public static function line(int $matches, int $scored, bool $byCrowd, int $pointsPerRound, int $score, int $max, ?string $locale = null): string
    {
        $line = self::matches($matches, $scored, $byCrowd, $locale);

        return $pointsPerRound > 1 ? $line.' · '.__('games.play.score', ['score' => LocalNumber::format($score, $locale), 'max' => LocalNumber::format($max, $locale)], $locale) : $line;
    }
}
