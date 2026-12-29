<?php

namespace App\Support\Locale;

use NumberFormatter;

/**
 * A count as the reader's language writes it: 1,234 in English, 1.234 in German, 1 234 in Russian — in the digits the
 * rest of the site is in, which are 0–9 in every language. The page's language unless another is named: a text written
 * for someone else, a push to a device, is in theirs.
 */
final class LocalNumber
{
    /** @var array<string, NumberFormatter> one per language, as a page writes many counts */
    private static array $formatters = [];

    public static function format(int $number, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $formatter = self::$formatters[$locale] ??= new NumberFormatter(LanguageRules::dateLocale($locale).'@numbers=latn', NumberFormatter::DECIMAL);

        return (string) $formatter->format($number);
    }
}
