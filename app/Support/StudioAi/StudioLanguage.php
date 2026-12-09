<?php

namespace App\Support\StudioAi;

use App\Support\Locale\LocaleManager;

/**
 * A language as the generation names it to the model — “Russian”, never
 * `ru` — and the project's default one, both as the site's locales say
 * (LocaleManager); a code the site does not know is named as it is.
 */
final class StudioLanguage
{
    public static function name(string $code): string
    {
        return app(LocaleManager::class)->label($code);
    }

    /** The project's default language: a plan's until it is given another. */
    public static function default(): string
    {
        return app(LocaleManager::class)->default();
    }
}
