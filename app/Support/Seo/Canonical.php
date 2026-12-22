<?php

namespace App\Support\Seo;

use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocaleManager;
use Illuminate\Http\Request;

/**
 * The one address a page is known by in search results: its own path, with
 * none of the visitor's choices in it. A page number stays, so each page of
 * the feed or of a profile's posts is a page of its own
 * (docs/architecture/seo.md) — the page shown, not the one asked for: a list
 * asked for a page past its last shows the last (ShowsAPageThatExists), and
 * names that one. A post's and a game's page name their own
 * (canonical_post_url(), the game's link) and never ask here.
 *
 * A language edition's page (`/de/about`) names itself while the edition is
 * offered to search engines (SearchableEditions) — the editions grow their
 * own posts and comments — and the plain address while it is not, beside its
 * noindex (Indexing). Its share card always names the plain address
 * (plainUrl()), and the languages of a page are linked to one another
 * (alternates()).
 */
final class Canonical
{
    private const string PAGE_SHOWN = 'seo.page_shown';

    /** The page a list showed in place of the one its address asked for, which does not exist. */
    public static function pageShown(Request $request, int $page): void
    {
        $request->attributes->set(self::PAGE_SHOWN, $page);
    }

    public static function url(Request $request): string
    {
        $prefix = app(LanguagePrefix::class);
        $edition = $prefix->current();
        $plain = self::plainUrl($request);

        return $edition !== null && app(SearchableEditions::class)->passes($edition) ? $prefix->swap($plain, $edition) : $plain;
    }

    /** The page's plain address, its page number kept: what its share card names, whichever edition draws it. */
    public static function plainUrl(Request $request): string
    {
        $prefix = app(LanguagePrefix::class);
        $url = $prefix->current() !== null ? $prefix->swap($request->url(), null) : $request->url();
        $shown = $request->attributes->get(self::PAGE_SHOWN);
        $page = is_int($shown) ? (string) $shown : $request->query('page');

        return is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/', $page) === 1 && $page !== '1'
            ? $url.'?page='.$page
            : $url;
    }

    /**
     * The same page in each language search engines are offered (hreflang),
     * by language: the plain address — English's, and the default for any
     * other — and the page in each edition offered (SearchableEditions). None
     * for a page left out of the index, an edition's not offered among them,
     * and none while no edition is offered.
     *
     * @return array<string, string>
     */
    public static function alternates(Request $request): array
    {
        $editions = app(SearchableEditions::class)->codes();

        if ($editions === [] || Indexing::directive($request, production: true) !== null) {
            return [];
        }

        $prefix = app(LanguagePrefix::class);
        $plain = self::plainUrl($request);
        $alternates = [app(LocaleManager::class)->default() => $plain];

        foreach ($editions as $edition) {
            $alternates[$edition] = $prefix->swap($plain, $edition);
        }

        return [...$alternates, 'x-default' => $plain];
    }
}
