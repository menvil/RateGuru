<?php

namespace App\Support\Seo;

use Illuminate\Http\Request;

/**
 * The one address a page is known by in search results: its own path, with
 * none of the visitor's choices in it. A page number stays, so each page of
 * the feed or of a profile's posts is a page of its own
 * (docs/architecture/seo.md). A post's and a game's page name their own
 * (canonical_post_url(), the game's link) and never ask here.
 */
final class Canonical
{
    public static function url(Request $request): string
    {
        $url = $request->url();
        $page = $request->query('page');

        return is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/', $page) === 1 && $page !== '1'
            ? $url.'?page='.$page
            : $url;
    }
}
