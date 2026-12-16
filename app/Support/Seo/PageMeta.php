<?php

namespace App\Support\Seo;

use App\Support\Settings\ResolvedProjectSettings;
use Illuminate\Support\Str;

/**
 * A page's title and description as search results and tabs show them
 * (docs/architecture/seo.md, "Titles and descriptions"): every title ends with
 * the site's name, the home page's is the name and the tagline, and every
 * text is the project's own, translated.
 */
final class PageMeta
{
    /** Longer descriptions are cut off by search results anyway. */
    public const int DESCRIPTION_LENGTH = 160;

    /** The tab's title: the page's own followed by the site's name, or the home page's when the page gives none. */
    public static function title(?string $page, ResolvedProjectSettings $settings): string
    {
        $site = $settings->siteName();
        $page = trim((string) $page);

        if ($page === '') {
            $tagline = trim((string) $settings->siteTagline());

            return $tagline === '' ? $site : $site.' — '.$tagline;
        }

        // A title that names the site already: a post's, a game's.
        return $page === $site || str_ends_with($page, ' · '.$site) ? $page : $page.' · '.$site;
    }

    /** One line of plain text, short enough for a search result; none for an empty one. */
    public static function description(?string $text): ?string
    {
        // Every kind of space counts, a no-break space too: a text of spaces alone is none.
        $text = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', strip_tags((string) $text)));

        return $text === '' ? null : Str::limit($text, self::DESCRIPTION_LENGTH, '');
    }

    /** The home page's: what the site says it is, or its tagline. */
    public static function homeDescription(ResolvedProjectSettings $settings): ?string
    {
        return self::description($settings->siteDescription()) ?? self::description($settings->siteTagline());
    }
}
