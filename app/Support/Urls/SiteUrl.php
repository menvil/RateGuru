<?php

namespace App\Support\Urls;

use App\Support\Locale\LanguagePrefix;

/**
 * A route's address on the site's own origin (`app.url`), whatever host the
 * request came in on — the address a post's canonical link names
 * (`PostUrl`), so a sitemap and robots.txt list the same pages the pages
 * name themselves. The plain address, or a language edition's when one is
 * named, whichever edition asks.
 */
final class SiteUrl
{
    /** @param  array<string, mixed>|string  $parameters */
    public static function route(string $name, array|string $parameters = [], ?string $edition = null): string
    {
        return app(LanguagePrefix::class)->route($edition, $name, $parameters);
    }
}
