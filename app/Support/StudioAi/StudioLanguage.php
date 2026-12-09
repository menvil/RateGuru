<?php

namespace App\Support\StudioAi;

/**
 * A language as the generation names it to the model — “Russian”, never
 * `ru` — from the site's installed locales (config/locales.php); a code the
 * site does not know is named as it is.
 */
final class StudioLanguage
{
    public static function name(string $code): string
    {
        $label = config("locales.supported.{$code}.label");

        return is_string($label) && $label !== '' ? $label : $code;
    }

    /** The project's default language: a plan's until it is given another. */
    public static function default(): string
    {
        $default = config('locales.default');

        return is_string($default) && $default !== '' ? $default : 'en';
    }
}
