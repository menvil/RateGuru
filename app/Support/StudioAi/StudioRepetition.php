<?php

namespace App\Support\StudioAi;

/**
 * The checks the code makes of what the model wrote, so the site does not
 * read the same from post to post: whether a text shares a run of three
 * words with one already used, the word it opens with, and whether it is a
 * rating. Unicode-aware, every language alike: a word is a run of letters
 * and digits, compared in lower case, an apostrophe inside it dropped — so
 * “you're” and “youre” are one word — and anything else, emoji included,
 * divides words.
 */
final class StudioRepetition
{
    /** How many words in a row make a phrase that may not repeat. */
    public const RUN = 3;

    /**
     * The words of a text, in lower case, in order.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = mb_strtolower(preg_replace("/(?<=[\\p{L}\\p{N}])['’ʼ](?=[\\p{L}\\p{N}])/u", '', $text) ?? $text);

        return preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches) > 0 ? $matches[0] : [];
    }

    /**
     * Every run of three words in a row a text has, as keys.
     *
     * @return array<string, true>
     */
    public static function runs(string $text): array
    {
        $words = self::words($text);
        $runs = [];

        for ($index = 0; $index + self::RUN <= count($words); $index++) {
            $runs[implode(' ', array_slice($words, $index, self::RUN))] = true;
        }

        return $runs;
    }

    /**
     * Every run of three words the texts have between them.
     *
     * @param  iterable<string>  $texts
     * @return array<string, true>
     */
    public static function runsOf(iterable $texts): array
    {
        $runs = [];

        foreach ($texts as $text) {
            $runs += self::runs($text);
        }

        return $runs;
    }

    /** @param  array<string, true>  $runs */
    public static function sharesRun(string $text, array $runs): bool
    {
        return $runs !== [] && array_intersect_key(self::runs($text), $runs) !== [];
    }

    /** The word a text opens with; none for a text with no word. */
    public static function firstWord(string $text): ?string
    {
        return self::words($text)[0] ?? null;
    }

    /**
     * Whether a text is a rating: a score out of something (“9/10”,
     * “8 out of 10”, “10 из 10”), or a short text that is little more than
     * a number (“solid 8”, “11!”).
     */
    public static function isRating(string $text): bool
    {
        if (preg_match('~(?<![\p{L}\p{N}])\d{1,3}(?:[.,]\d)?\s*(?:/|out\s+of|of|из|von|sur|su|de|na|z|от|з)\s*(?:5|10|100)(?![\p{N}])~iu', $text) === 1) {
            return true;
        }

        $words = self::words($text);

        if (count($words) > 3) {
            return false;
        }

        foreach ($words as $word) {
            if (preg_match('/^(?:[1-9]|1[01]|100)$/', $word) === 1) {
                return true;
            }
        }

        return false;
    }
}
