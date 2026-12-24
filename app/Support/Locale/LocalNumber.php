<?php

namespace App\Support\Locale;

use NumberFormatter;

/**
 * A count as the reader's language writes it: 1,234 in English, 1.234 in German, 1 234 in Russian — in the digits the
 * rest of the site is in, which are 0–9 in every language.
 */
final class LocalNumber
{
    public static function format(int $number): string
    {
        $formatter = new NumberFormatter(LanguageRules::dateLocale(app()->getLocale()).'@numbers=latn', NumberFormatter::DECIMAL);

        return (string) $formatter->format($number);
    }
}
