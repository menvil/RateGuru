<?php

namespace App\Http\Controllers\Seo;

use App\Http\Controllers\Controller;
use App\Support\Urls\SiteUrl;
use Illuminate\Http\Response;

/**
 * robots.txt (docs/architecture/seo.md, "Indexing"): it only keeps crawlers
 * off addresses that are never pages — shares on their way to a provider,
 * notification opens, the admin. A page left out of the index is still
 * fetched, so its noindex header is seen. Anywhere but production, nothing
 * is fetched.
 */
final class RobotsTxtController extends Controller
{
    /** Never pages: each one does something, or leads away. */
    // The admin without a trailing slash: its root as well as every page under it.
    public const array NEVER_FETCHED = ['/posts/*/share/', '/games/*/share/', '/push/', '/admin'];

    public function __invoke(): Response
    {
        $rules = app()->isProduction()
            ? array_map(fn (string $path): string => 'Disallow: '.$path, self::NEVER_FETCHED)
            : ['Disallow: /'];
        // Where the pages to index are listed, in production alone: anywhere else nothing is fetched.
        $sitemap = app()->isProduction() ? ['', 'Sitemap: '.SiteUrl::route('sitemap')] : [];

        return response(implode("\n", ['User-agent: *', ...$rules, ...$sitemap])."\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
