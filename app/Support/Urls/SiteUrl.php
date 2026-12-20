<?php

namespace App\Support\Urls;

use App\Support\Locale\LanguagePrefix;

/**
 * A route's address on the site's own origin (`app.url`), whatever host the
 * request came in on — the address a post's canonical link names
 * (`PostUrl`), so a sitemap and robots.txt list the same pages the pages
 * name themselves. The plain address, whichever language edition asks.
 */
final class SiteUrl
{
    /** @param  array<string, mixed>|string  $parameters */
    public static function route(string $name, array|string $parameters = []): string
    {
        $path = app(LanguagePrefix::class)->plain(fn (): string => route($name, $parameters, absolute: false));

        // The home page is the origin itself, as Laravel writes it and a page's canonical names it.
        return rtrim((string) config('app.url'), '/').($path === '/' ? '' : $path);
    }
}
