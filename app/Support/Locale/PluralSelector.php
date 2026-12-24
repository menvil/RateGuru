<?php

namespace App\Support\Locale;

use Illuminate\Translation\MessageSelector;

/**
 * Laravel's plural rules, with the installed languages it has none for
 * answered by the rule they share (LanguageRules::PLURAL_RULES), and those it
 * is wrong about by their own (LanguageRules::FIRST_FORM_BUT_ELEVEN).
 */
final class PluralSelector extends MessageSelector
{
    /**
     * @param  string  $locale
     * @param  float|int  $number
     */
    public function getPluralIndex($locale, $number): int
    {
        if (isset(LanguageRules::FIRST_FORM_BUT_ELEVEN[$locale])) {
            return (int) $number % 10 === 1 && (int) $number % 100 !== 11 ? 0 : 1;
        }

        return parent::getPluralIndex(LanguageRules::pluralLocale($locale), $number);
    }
}
