<?php

namespace App\Support\Locale;

use NumberFormatter;

/**
 * A number as the reader's language writes it: 1,234 in English, 1.234 in German, 1 234 in Russian; 12.5 in English,
 * 12,5 in German — in the digits the rest of the site is in, which are 0–9 in every language. The page's language
 * unless another is named: a text written for someone else, a push to a device, is in theirs.
 */
final class LocalNumber
{
    /** @var array<string, NumberFormatter> one per language and kind of number, as a page writes many */
    private static array $formatters = [];

    /** A count. */
    public static function format(int $number, ?string $locale = null): string
    {
        return (string) self::formatter(NumberFormatter::DECIMAL, 0, $locale)->format($number);
    }

    /**
     * A number with a fraction, to at most this many places: a whole one without them, as the site writes a share —
     * "90", "87.5". For a text that puts the % in itself.
     */
    public static function decimal(float $number, int $fractionDigits, ?string $locale = null): string
    {
        return (string) self::formatter(NumberFormatter::DECIMAL, $fractionDigits, $locale)->format($number);
    }

    /**
     * A share out of 100 with its percent sign where the reader's language puts it — "87.5%", "87,5 %" in German,
     * "%87,5" in Turkish — to at most this many places, as decimal() writes the number.
     */
    public static function percent(float $percent, int $fractionDigits, ?string $locale = null): string
    {
        // Rounded as a share out of 100 first: divided first, 87.35 becomes 0.8734999… and would round down to 87.3,
        // where decimal() writes 87.4.
        return (string) self::formatter(NumberFormatter::PERCENT, $fractionDigits, $locale)->format(round($percent, $fractionDigits) / 100);
    }

    private static function formatter(int $style, int $fractionDigits, ?string $locale): NumberFormatter
    {
        $locale ??= app()->getLocale();

        return self::$formatters["{$locale}:{$style}:{$fractionDigits}"] ??= tap(
            new NumberFormatter(LanguageRules::dateLocale($locale).'@numbers=latn', $style),
            function (NumberFormatter $formatter) use ($fractionDigits): void {
                $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
                $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $fractionDigits);
            },
        );
    }
}
