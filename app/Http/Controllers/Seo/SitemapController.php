<?php

namespace App\Http\Controllers\Seo;

use App\Http\Controllers\Controller;
use App\Livewire\Feed\FeedPage;
use App\Queries\Seo\SitemapQuery;
use App\Support\Seo\SearchableEditions;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Urls\SiteUrl;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sitemap (docs/architecture/seo.md, "Sitemap"): an index of files, each
 * the pages of one kind search engines may index — the home page, the SFW
 * feed while it has a post, and the static pages, the live games, the published posts with their pictures,
 * the profiles worth a result. While guests cannot view the site, only its
 * static pages are open to a crawler, so only they are listed. A file is
 * built at most once an hour.
 *
 * Each language edition offered to search (SearchableEditions) has files of
 * its own for the pages that name themselves there: `pages-de`, its home
 * page and static pages, and `profiles-de-1` on. A post is listed once, at
 * the address it names (PostUrl::canonical()), and a game at its plain one.
 */
final class SitemapController extends Controller
{
    private const int CACHE_SECONDS = 3600;

    private const array STATIC_PAGES = ['pages.about', 'pages.privacy', 'pages.terms', 'pages.cookies', 'pages.guidelines', 'pages.copyright', 'pages.contact'];

    public function __construct(
        private readonly SitemapQuery $query,
        private readonly ProjectSettingsManager $settings,
        private readonly SearchableEditions $editions,
    ) {}

    public function index(): Response
    {
        $xml = $this->remembered($this->cacheKey('index'), function (): string {
            $files = ['pages'];

            if ($this->guestsMayView()) {
                // Listed only with a game in it: a file with nothing in it is never offered.
                if ($this->settings->featureEnabled('allow_games') && $this->query->games() !== []) {
                    $files[] = 'games';
                }

                $now = CarbonImmutable::now();

                for ($file = 1, $last = $this->query->postFiles(); $file <= $last; $file++) {
                    $files[] = "posts-{$file}";
                }

                for ($file = 1, $last = $this->query->profileFiles($now); $file <= $last; $file++) {
                    $files[] = "profiles-{$file}";
                }
            }

            foreach ($this->editions->codes() as $edition) {
                $files[] = "pages-{$edition}";

                for ($file = 1, $last = $this->guestsMayView() ? $this->query->profileFiles(CarbonImmutable::now()) : 0; $file <= $last; $file++) {
                    $files[] = "profiles-{$edition}-{$file}";
                }
            }

            // A file kept as missing before it had rows has them now that it is listed: it is built when next asked for,
            // rather than answering 404 for the rest of its hour from the address the index gives.
            foreach ($files as $file) {
                if (Cache::get($this->cacheKey($file)) === '') {
                    Cache::forget($this->cacheKey($file));
                }
            }

            $entries = array_map(fn (string $file): string => '<sitemap><loc>'.self::escape(SiteUrl::route('sitemaps.file', ['file' => $file])).'</loc></sitemap>', $files);

            return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.implode('', $entries).'</sitemapindex>'."\n";
        });

        return self::xml($xml);
    }

    public function file(string $file): Response
    {
        // An edition's file, of an edition not in search — editions off, a code that is no language — is found
        // missing before anything is kept of it: neither a lock nor an hour's empty entry for each name asked.
        abort_if(preg_match('/^(?:pages|profiles)-([a-z]{2,3})(?:-|$)/', $file, $edition) === 1 && ! $this->editions->passes($edition[1]), 404);

        // A file that does not exist is kept as such for the hour too (''), so asking for it again — a crawler, or
        // anyone — builds nothing, until the index lists it.
        $xml = $this->remembered($this->cacheKey($file), fn (): string => $this->build($file) ?? '');

        abort_if($xml === '', 404);

        return self::xml($xml);
    }

    /**
     * What is kept under the key, or built once and kept for the hour: a
     * second request that misses while the first builds waits for it and
     * takes what it wrote, so a file is built at most once an hour. One that
     * waits past the lock builds it itself rather than fail the crawler.
     *
     * @param  callable(): string  $build
     */
    private function remembered(string $key, callable $build): string
    {
        $kept = Cache::get($key);

        if (is_string($kept)) {
            return $kept;
        }

        try {
            return Cache::lock("{$key}:building", 30)->block(10, function () use ($key, $build): string {
                $kept = Cache::get($key);

                if (is_string($kept)) {
                    return $kept;
                }

                $built = $build();
                Cache::put($key, $built, self::CACHE_SECONDS);

                return $built;
            });
        } catch (LockTimeoutException) {
            return $build();
        }
    }

    private function build(string $file): ?string
    {
        if (preg_match('/^pages(?:-([a-z]{2,3}))?$/', $file, $pages) === 1) {
            $edition = $pages[1] ?? null;

            if ($edition !== null && ! $this->editions->passes($edition)) {
                return null;
            }

            $urls = array_map(fn (string $route): array => ['loc' => SiteUrl::route($route, edition: $edition)], self::STATIC_PAGES);

            if (! $this->guestsMayView()) {
                return self::urlset($urls);
            }

            // The SFW feed beside the home page, while it has a post to show (FeedPage::SFW_ROUTE).
            $feeds = [['loc' => SiteUrl::route('feed', edition: $edition)]];

            if ($this->query->hasSafePosts()) {
                $feeds[] = ['loc' => SiteUrl::route(FeedPage::SFW_ROUTE, edition: $edition)];
            }

            return self::urlset([...$feeds, ...$urls]);
        }

        if (! $this->guestsMayView()) {
            return null;
        }

        if ($file === 'games') {
            $games = $this->settings->featureEnabled('allow_games') ? $this->query->games() : [];

            return $games === [] ? null : self::urlset($games);
        }

        if (preg_match('/^(posts|profiles)(?:-([a-z]{2,3}))?-([1-9][0-9]{0,4})$/', $file, $match) !== 1) {
            return null;
        }

        $edition = $match[2] !== '' ? $match[2] : null;

        // A post is listed once, at the address it names; an edition lists the profiles while it is offered.
        if ($edition !== null && ($match[1] === 'posts' || ! $this->editions->passes($edition))) {
            return null;
        }

        $page = (int) $match[3];
        $now = CarbonImmutable::now();

        // Past the last file: answered from the count, before any page of rows is read at that offset.
        if ($page > ($match[1] === 'posts' ? $this->query->postFiles() : $this->query->profileFiles($now))) {
            return null;
        }

        $urls = $match[1] === 'posts' ? $this->query->posts($page) : $this->query->profiles($page, $now, $edition);

        return $urls === [] ? null : self::urlset($urls, images: $match[1] === 'posts');
    }

    /**
     * Keyed by the switches that decide what is listed — guests viewing the
     * site, games on, the editions offered to search — so turning one off
     * takes its pages out at once rather than within the hour a file is kept.
     */
    private function cacheKey(string $file): string
    {
        $guests = $this->guestsMayView() ? 'guests' : 'members';
        $games = $this->settings->featureEnabled('allow_games') ? 'games' : 'no-games';
        $editions = $this->editions->codes();
        // The files hold the pictures' addresses: a site that moves them to another host lists them there at once.
        $media = $this->settings->current()->mediaUrl();

        return "seo:sitemap:{$guests}:{$games}:".($editions === [] ? '' : 'editions-'.implode('-', $editions).':').($media === null ? '' : 'media-'.md5($media).':').$file;
    }

    private function guestsMayView(): bool
    {
        return $this->settings->featureEnabled('allow_guest_viewing');
    }

    /** @param  list<array{loc: string, lastmod?: ?string, image?: ?string}>  $urls */
    private static function urlset(array $urls, bool $images = false): string
    {
        $entries = array_map(function (array $url) use ($images): string {
            $entry = '<url><loc>'.self::escape($url['loc']).'</loc>';

            if (($url['lastmod'] ?? null) !== null) {
                $entry .= '<lastmod>'.self::escape($url['lastmod']).'</lastmod>';
            }

            if ($images && ($url['image'] ?? null) !== null) {
                $entry .= '<image:image><image:loc>'.self::escape($url['image']).'</image:loc></image:image>';
            }

            return $entry.'</url>';
        }, $urls);

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'.($images ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' : '').'>'
            .implode('', $entries).'</urlset>'."\n";
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function xml(string $xml): Response
    {
        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            // Kept on the server for the hour, but asked again each time: a switch turned off takes its
            // pages out at once, which a copy kept by a crawler or a proxy for the hour would not.
            'Cache-Control' => 'public, no-cache',
        ]);
    }
}
