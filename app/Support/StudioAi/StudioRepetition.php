<?php

namespace App\Support\StudioAi;

use IntlBreakIterator;
use IntlChar;
use IntlRuleBasedBreakIterator;

/**
 * The checks the code makes of what the model wrote, so the site does not
 * read the same from post to post: whether a text shares a run of three
 * words with one already used, the word it opens with, and whether it is a
 * rating. Every language alike: words are found by the Unicode word rules
 * (ICU's word break iterator), so a word keeps its combining marks
 * (Devanagari, Bengali) and a script written without spaces (Chinese,
 * Japanese, Thai) is split into its words rather than read as one; words
 * are compared in lower case, an apostrophe inside one dropped — so “you're”
 * and “youre” are one word — and anything else, emoji included, divides
 * them.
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
        $iterator = IntlBreakIterator::createWordInstance('');

        // ICU's word iterator is rule based; without it, words of letters, marks and numbers.
        if (! $iterator instanceof IntlRuleBasedBreakIterator) {
            return preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower(preg_replace("/(?<=[\\p{L}\\p{N}])['’ʼ](?=[\\p{L}\\p{N}])/u", '', $text) ?? $text), $matches) > 0 ? $matches[0] : [];
        }

        $iterator->setText($text);
        $words = [];
        $start = $iterator->first();

        for ($end = $iterator->next(); $end !== IntlBreakIterator::DONE; $start = $end, $end = $iterator->next()) {
            // Letters, numbers, kana and ideographs; never spaces, punctuation or emoji.
            if ($iterator->getRuleStatus() < IntlBreakIterator::WORD_NONE_LIMIT) {
                continue;
            }

            $word = preg_replace("/['’ʼ]/u", '', mb_strtolower(substr($text, $start, $end - $start))) ?? '';

            if ($word !== '') {
                $words[] = $word;
            }
        }

        return $words;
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
     * “8 out of 10”, “10 из 10”), or a number alone or after one word
     * (“11!”, “solid 8”) — never a text that merely has a number in it, such
     * as “Top 10 moment” or “2 people here”. Digits of every script count as
     * their numbers (“١٠/١٠”).
     */
    public static function isRating(string $text): bool
    {
        $text = preg_replace_callback('/\p{Nd}/u', fn (array $digit): string => (string) IntlChar::charDigitValue($digit[0]), $text) ?? $text;

        if (preg_match('~(?<![\p{L}\p{N}])\d{1,3}(?:[.,]\d)?\s*(?:/|out\s+of|of|из|von|sur|su|de|na|z|от|з)\s*(?:5|10|100)(?![\p{N}])~iu', $text) === 1) {
            return true;
        }

        $words = self::words($text);
        $last = match (count($words)) {
            1 => $words[0],
            2 => $words[1],
            default => null,
        };

        return $last !== null && preg_match('/^(?:[1-9]|1[01]|100)(?:[.,]\d)?$/', $last) === 1;
    }
}
