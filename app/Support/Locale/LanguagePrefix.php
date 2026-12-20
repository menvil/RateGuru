<?php

namespace App\Support\Locale;

use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * The language edition an address names in front of its path — `/de/posts/12`
 * is the German edition's — and the links a page drawn at one keeps it in
 * (docs/architecture/language-editions.md).
 *
 * An edition and the interface language are two things. The edition is the
 * site's German side: which content it shows, the links it keeps. The
 * interface is the visitor's own language (SetLocale): a visitor who chose
 * one reads every edition in it, and only one who never chose reads an
 * edition in its language. Nothing here writes a choice.
 *
 * A language has an edition while Project settings has language editions on
 * (feature flag `language_editions`), the project offers the language
 * (LocaleManager::isEnabled()), and it is not the default: English is the
 * plain address. While the switch is off no address is an edition and no
 * link carries a prefix, so the site is what it was without them.
 *
 * The prefix is taken off before the router reads the request
 * (ReadLanguagePrefix), so routes, their names, `request()->is()` and the
 * route cache read the plain path; URL::formatPathUsing() puts it back on the
 * paths Laravel generates (format()). A route takes a prefix when its group
 * says so (`language_prefix`): the pages a visitor reads and the forms on
 * them. A machine endpoint, the admin, Livewire's own endpoints, robots.txt
 * and the sitemaps never do, and a prefixed request for one is not found.
 *
 * Only the current visitor's links follow the edition. What is made for
 * someone else — a share, og:url, a canonical link, a notification — is
 * built as a plain page would build it (plain()).
 */
final class LanguagePrefix
{
    /** The route action key a page's group sets to take a prefix. */
    public const string ROUTE_ACTION = 'language_prefix';

    /** The Livewire memo a component drawn at an edition carries it in (SupportLanguagePrefix). */
    public const string MEMO = 'languagePrefix';

    /** The Project settings feature flag that switches language editions on. */
    public const string SWITCH = 'language_editions';

    private ?string $current = null;

    /** @var array<string, bool> whether a generated path leads to a page that takes a prefix, by path */
    private array $pathTakes = [];

    public function __construct(
        private readonly LocaleManager $locales,
        private readonly ProjectSettingsManager $settings,
        private readonly Router $router,
    ) {}

    /** Whether Project settings has language editions on. */
    public function switchedOn(): bool
    {
        return $this->settings->featureEnabled(self::SWITCH);
    }

    /**
     * Whether a language has an edition of its own: the switch on, the
     * language offered, and not the default, whose edition is the plain address.
     */
    public function hasEdition(string $locale): bool
    {
        return ! $this->locales->isDefault($locale) && $this->locales->isEnabled($locale) && $this->switchedOn();
    }

    /** The edition the address being served names, or null at a plain address. */
    public function current(): ?string
    {
        return $this->current;
    }

    /** Serves what follows as this edition — or plain, for null or a language without one. */
    public function use(?string $locale): void
    {
        $this->current = $locale !== null && $this->hasEdition($locale) ? $locale : null;
    }

    /**
     * Builds addresses as a page of another edition — or a plain one — would.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function within(?string $locale, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->use($locale);

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * Builds addresses as a plain page would: what is shared, or made for
     * someone else.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function plain(Closure $callback): mixed
    {
        $previous = $this->current;
        $this->current = null;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * A route's address in an edition — the plain one for null, or for a
     * language without an edition — on the site's own origin (`app.url`),
     * whatever page asks: what a canonical link, an alternate or the sitemap
     * names. Built absolute, so the edition of the page asking never comes
     * off it with the request's base URL.
     */
    public function route(?string $edition, string $name, mixed $parameters = []): string
    {
        $generator = app('url');
        $url = $this->within($edition, fn (): string => route($name, $parameters));

        // Within the site: what follows the root it was built from — the host asked, and the folder the site is installed
        // in, which `app.url` names too.
        $root = $generator->formatRoot($generator->formatScheme());
        $within = str_starts_with($url, $root) ? substr($url, strlen($root)) : (string) parse_url($url, PHP_URL_PATH);

        // The home page is the origin itself, as Laravel writes it.
        return rtrim((string) config('app.url'), '/').(in_array($within, ['', '/'], true) ? '' : $within);
    }

    /**
     * The installed language a path starts with — `/de` or `/de/…` — whether
     * it has an edition or not: ReadLanguagePrefix decides what becomes of
     * it. A code that is no installed language is just a path.
     */
    public function candidate(string $path): ?string
    {
        if (preg_match('#^/([a-z]{2,3})(?=/|$)#', $path, $match) !== 1) {
            return null;
        }

        return $this->locales->isSupported($match[1]) ? $match[1] : null;
    }

    /**
     * A path of this site as its plain page's, to match it to a page by: an
     * edition's prefix taken off — `/de/posts/12` is `/posts/12` — and any
     * other path as it is, the prefix of a language without an edition among
     * them, as such an address serves no page of its own.
     */
    public function plainPath(string $path): string
    {
        $code = $this->candidate($path);

        return $code !== null && $this->hasEdition($code) ? $this->strip($path) : $path;
    }

    /** The path without its prefix: `/de/posts/12` is `/posts/12`, `/de` is `/`. */
    public function strip(string $path): string
    {
        $code = $this->candidate($path);

        return $code === null ? $path : '/'.ltrim(substr($path, strlen($code) + 1), '/');
    }

    /**
     * The same address in another edition — or plain, for null or a language
     * without one — when it names a page that takes a prefix; anything else
     * is left as it is. Its origin, query and fragment stay.
     */
    public function swap(string $url, ?string $locale): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return $url;
        }

        // Within the site: the folder it is installed under, if any, put back once the page's prefix is.
        [$installed, $path] = $this->withinSite($parts['path'] ?? '/');
        $path = $this->strip($path);
        $path = $this->within($locale, fn (): string => $this->format($path, null));
        $path = $installed === null ? $path : $installed.($path === '/' ? '' : $path);
        $origin = isset($parts['host'])
            ? ($parts['scheme'] ?? 'https').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
            : '';

        // The home page is the origin itself, as Laravel writes it.
        return $origin.($origin !== '' && $path === '/' ? '' : $path)
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    /**
     * Where the language switcher sends a visitor from this page for this
     * language: the same page in the chosen language's edition when they were
     * reading an edition — `/de/x` to `/fr/x`, to `/x` for English — and the
     * page itself when they were at a plain address, or editions are off.
     */
    public function afterChoosing(string $url, string $locale): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || $this->candidate($this->withinSite($path)[1]) === null || ! $this->switchedOn()) {
            return $url;
        }

        return $this->swap($url, $locale);
    }

    /**
     * A path of the site's as its routes read it, and the folder the site is
     * installed under — `/community/de/about` is `/de/about` under
     * `/community` — or the path as it is, and null, for a site at the root
     * or a path not under its folder.
     *
     * @return array{0: ?string, 1: string}
     */
    private function withinSite(string $path): array
    {
        $generator = app('url');
        $installed = rtrim((string) parse_url($generator->formatRoot($generator->formatScheme()), PHP_URL_PATH), '/');

        if ($installed === '' || ($path !== $installed && ! str_starts_with($path, $installed.'/'))) {
            return [null, $path];
        }

        return [$installed, substr($path, strlen($installed)) ?: '/'];
    }

    /** Whether a route takes a prefix: its group says so. */
    public function takes(Route $route): bool
    {
        return $route->getAction(self::ROUTE_ACTION) === true;
    }

    /**
     * A generated path, with the current edition's prefix in front when it
     * leads to a page that takes one (URL::formatPathUsing()). A path given
     * without its route — url('/about') — is matched against the routes to
     * tell.
     */
    public function format(string $path, ?Route $route): string
    {
        if ($this->current === null) {
            return $path;
        }

        if (! ($route !== null ? $this->takes($route) : $this->pathTakes($path))) {
            return $path;
        }

        return '/'.$this->current.($path === '/' ? '' : $path);
    }

    private function pathTakes(string $path): bool
    {
        // Already prefixed, or the prefix of a language without an edition: it matches no route, and is left alone.
        if ($this->candidate($path) !== null) {
            return false;
        }

        if (! array_key_exists($path, $this->pathTakes)) {
            $route = $this->routeFor(Request::create($path));
            $this->pathTakes[$path] = $route !== null && $this->takes($route);
        }

        return $this->pathTakes[$path];
    }

    /**
     * The route a request would be served by, as the router picks it — a
     * fallback route last — without binding it: the collection hands back the
     * very route being served, and binding it to this request would put this
     * path's parameters on the page's own route.
     */
    private function routeFor(Request $request): ?Route
    {
        [$fallbacks, $routes] = collect($this->router->getRoutes()->get($request->getMethod()))
            ->partition(fn (Route $route): bool => $route->isFallback);

        return $routes->merge($fallbacks)->first(fn (Route $route): bool => $route->matches($request));
    }
}
