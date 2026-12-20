<?php

namespace App\Support\Seo;

use App\Support\Locale\LanguagePrefix;
use Illuminate\Http\Request;

/**
 * The one address a page is known by in search results: its own path, with
 * none of the visitor's choices in it. A page number stays, so each page of
 * the feed or of a profile's posts is a page of its own
 * (docs/architecture/seo.md). A post's and a game's page name their own
 * (canonical_post_url(), the game's link) and never ask here.
 *
 * A language edition's page (`/de/about`) names the plain address, as the
 * share card beside it does: editions do not name addresses of their own to
 * search engines yet (docs/architecture/language-editions.md).
 */
final class Canonical
{
    public static function url(Request $request): string
    {
        $prefix = app(LanguagePrefix::class);
        $url = $prefix->current() !== null ? $prefix->swap($request->url(), null) : $request->url();
        $page = $request->query('page');

        return is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/', $page) === 1 && $page !== '1'
            ? $url.'?page='.$page
            : $url;
    }
}
