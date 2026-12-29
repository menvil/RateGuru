<?php

namespace App\Support\Analytics\Funnels;

use Normalizer;

/**
 * What a funnel is called: kept in one form, told from the others as it
 * looks, and made different by a number where a copy would share one.
 */
final class FunnelName
{
    /** The most of a name a number is put after, so that both fit where names are kept. */
    private const int NUMBERED = 115;

    /** A name as it is kept: whatever looks the same is the same — one space between words, no character nobody sees, each letter written one way. */
    public static function tidy(string $name): string
    {
        // Spaces are made one before what nobody sees goes, as a tab and a line break are both, and again after it, as it may have stood between two.
        $tidy = trim((string) preg_replace(['/[\s\p{Z}]+/u', '/[\x00-\x1F\x7F\x{200B}\x{2060}\x{FEFF}]/u', '/ {2,}/'], [' ', '', ' '], $name));

        // False of what is no text at all, which is no name.
        return (string) Normalizer::normalize($tidy);
    }

    /**
     * Whether one of the names given is this one, in whatever case: two alike
     * couldn't be told apart where one is picked.
     *
     * @param  iterable<string>  $taken  few enough to compare here, as no engine folds every script's case alike
     */
    public static function isTaken(string $name, iterable $taken): bool
    {
        return isset(self::folded($taken)[self::fold($name)]);
    }

    /**
     * A name none of those given is: this one, or with the first number free
     * after it. A number it ends in gives way to that one only when it counts
     * copies — one is called the same without it —: “Round 8” says something
     * of its own.
     *
     * @param  iterable<string>  $taken
     */
    public static function free(string $name, iterable $taken): string
    {
        $taken = self::folded($taken);
        $unnumbered = (string) preg_replace('/ \d{1,3}$/D', '', $name);
        // Cut in the middle of the name, it can end in a space: one more before the number would make two.
        $base = rtrim(mb_substr(isset($taken[self::fold($unnumbered)]) ? $unnumbered : $name, 0, self::NUMBERED));
        $free = $name;

        for ($n = 2; isset($taken[self::fold($free)]); $n++) {
            $free = $base.' '.$n;
        }

        return $free;
    }

    /**
     * @param  iterable<string>  $names
     * @return array<array-key, true>
     */
    private static function folded(iterable $names): array
    {
        $folded = [];

        foreach ($names as $name) {
            $folded[self::fold($name)] = true;
        }

        return $folded;
    }

    private static function fold(string $name): string
    {
        return mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
    }
}
