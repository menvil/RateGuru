<?php

namespace App\Support\Personas;

use IntlChar;

/**
 * Whether a string is one emoji, a single character as the eye reads it (a
 * grapheme cluster): a keycap (1️⃣, #️⃣), a flag (two regional indicators), or
 * a pictograph shown as an emoji by default (🙈) or asked to be one with
 * U+FE0F or a skin tone (❤️, 👍🏽) — and whatever joins it into one (😮‍💨). A
 * symbol that reads as text unless asked otherwise (©, ™, ✔), a digit, a
 * letter or a space is none.
 *
 * Read with ICU's character properties (intl, which the application requires)
 * rather than a regular expression: PCRE learnt the emoji properties only in
 * 10.40, and a host whose PHP links an older system PCRE refuses such a
 * pattern outright, failing every check that uses it.
 */
final class OneEmoji
{
    /** ICU's UProperty numbers (uchar.h), which PHP's IntlChar names no constant for. */
    private const EMOJI_PRESENTATION = 58;

    private const EMOJI_MODIFIER = 59;

    private const EXTENDED_PICTOGRAPHIC = 64;

    private const VARIATION_SELECTOR_EMOJI = 0xFE0F;

    private const KEYCAP = 0x20E3;

    public static function is(mixed $value): bool
    {
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8') || grapheme_strlen($value) !== 1) {
            return false;
        }

        $points = array_map(fn (string $character): int => (int) IntlChar::ord($character), mb_str_split($value));

        return self::keycap($points) || self::flag($points) || self::pictograph($points);
    }

    /** @param  list<int>  $points */
    private static function keycap(array $points): bool
    {
        $base = in_array($points[0], [0x23, 0x2A], true) || ($points[0] >= 0x30 && $points[0] <= 0x39);

        return $base && ($points === [$points[0], self::KEYCAP] || $points === [$points[0], self::VARIATION_SELECTOR_EMOJI, self::KEYCAP]);
    }

    /** @param  list<int>  $points */
    private static function flag(array $points): bool
    {
        return count($points) === 2 && self::regionalIndicator($points[0]) && self::regionalIndicator($points[1]);
    }

    /** @param  list<int>  $points */
    private static function pictograph(array $points): bool
    {
        $first = $points[0];

        if (self::regionalIndicator($first)) {
            return false;
        }

        if (IntlChar::hasBinaryProperty($first, self::EMOJI_PRESENTATION)) {
            $rest = array_slice($points, 1);
        } elseif (
            IntlChar::hasBinaryProperty($first, self::EXTENDED_PICTOGRAPHIC)
            && isset($points[1])
            && ($points[1] === self::VARIATION_SELECTOR_EMOJI || IntlChar::hasBinaryProperty($points[1], self::EMOJI_MODIFIER))
        ) {
            $rest = array_slice($points, 2);
        } else {
            return false;
        }

        foreach ($rest as $point) {
            if (self::letterNumberSpaceOrControl($point)) {
                return false;
            }
        }

        return true;
    }

    private static function regionalIndicator(int $point): bool
    {
        return $point >= 0x1F1E6 && $point <= 0x1F1FF;
    }

    private static function letterNumberSpaceOrControl(int $point): bool
    {
        return in_array(IntlChar::charType($point), [
            IntlChar::CHAR_CATEGORY_UPPERCASE_LETTER,
            IntlChar::CHAR_CATEGORY_LOWERCASE_LETTER,
            IntlChar::CHAR_CATEGORY_TITLECASE_LETTER,
            IntlChar::CHAR_CATEGORY_MODIFIER_LETTER,
            IntlChar::CHAR_CATEGORY_OTHER_LETTER,
            IntlChar::CHAR_CATEGORY_DECIMAL_DIGIT_NUMBER,
            IntlChar::CHAR_CATEGORY_LETTER_NUMBER,
            IntlChar::CHAR_CATEGORY_OTHER_NUMBER,
            IntlChar::CHAR_CATEGORY_SPACE_SEPARATOR,
            IntlChar::CHAR_CATEGORY_LINE_SEPARATOR,
            IntlChar::CHAR_CATEGORY_PARAGRAPH_SEPARATOR,
            IntlChar::CHAR_CATEGORY_CONTROL_CHAR,
        ], true);
    }
}
