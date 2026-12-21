<?php

namespace App\Http\Middleware;

use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocaleManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes a language edition off the front of an address — `/de/posts/12` —
 * before the router reads it (LanguagePrefix). Global, so it runs before
 * routing, after the trusted proxies have settled the scheme and host.
 *
 * The prefix becomes part of the request's base URL, the way an application
 * installed under a folder is served: the router, the route names and
 * `request()->is()` see `/posts/12`, while `url()`, `fullUrl()`, the
 * paginator and the address kept to return to after signing in keep
 * `/de/posts/12`. Generated links start from the site's root again
 * (URL::forceRootUrl()), and LanguagePrefix::format() puts the prefix back on
 * the ones that lead to a page taking it.
 *
 * Only a language with an edition is served at its prefix. Any other
 * installed language's prefix leads to the plain address, its query kept:
 *
 *  - English, the default, for good (301): its edition is the plain address;
 *  - every prefix while Project settings has language editions off, and one
 *    of a language the project does not offer, for now (302): either may be
 *    switched on.
 *
 * Only a page asked for (GET, HEAD) is redirected. A form sent to such an
 * address — from a page drawn at an edition since switched off or withdrawn,
 * a sign-out among them — is served at its plain address in place: a
 * redirect would bring it back as a page asked for, without what it sent.
 * A route taking no prefix finds no page there either.
 *
 * No redirect ever depends on the visitor's language. A code that is no
 * installed language is just a path, and finds no page.
 */
final class ReadLanguagePrefix
{
    /** The request attribute that holds the edition mounted and the address as it came in. */
    private const string MOUNTED = 'language_prefix.mounted';

    /** The request attribute that holds the prefix a form sent to a withdrawn edition came with, served plain. */
    private const string SERVED_PLAIN = 'language_prefix.served_plain';

    public function __construct(
        private readonly LanguagePrefix $prefix,
        private readonly LocaleManager $locales,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Reset for every request: a test sends many through one application.
        $this->prefix->use(null);
        URL::forceRootUrl(null);

        $path = $request->getPathInfo();
        $code = $this->prefix->candidate($path);

        if ($code === null) {
            return $next($request);
        }

        $status = match (true) {
            ! $this->prefix->switchedOn() => 302,
            $this->locales->isDefault($code) => 301,
            ! $this->locales->isEnabled($code) => 302,
            default => null,
        };

        if ($status !== null && ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $this->servePlain($request, $code);

            return $next($request);
        }

        if ($status !== null) {
            $query = (string) $request->server->get('QUERY_STRING', '');

            return redirect()->to($this->prefix->strip($path).($query !== '' ? '?'.$query : ''), $status);
        }

        $this->mount($request, $code);

        return $next($request);
    }

    /** Whether a request came in at a prefix — an edition's, or one served plain — so it finds only a page that takes one. */
    public static function cameAtPrefix(Request $request): bool
    {
        return self::editionOf($request) !== null || is_string($request->attributes->get(self::SERVED_PLAIN));
    }

    /** The edition a request is served at — its prefix, mounted — or null for a plain address. */
    public static function editionOf(Request $request): ?string
    {
        $mounted = $request->attributes->get(self::MOUNTED);

        return is_array($mounted) && is_string($mounted['code'] ?? null) ? $mounted['code'] : null;
    }

    /**
     * The path a request came in at, its edition's prefix in front —
     * `/de/posts/12`, or `/posts/12` at a plain address: the page a visit
     * records it landed on, so an edition's visitors are told apart.
     */
    public static function pathAsItCameIn(Request $request): string
    {
        $edition = self::editionOf($request);

        return '/'.trim(($edition !== null ? $edition.'/' : '').trim($request->path(), '/'), '/');
    }

    /**
     * The request as it would be at the plain address — a copy, its query
     * string untouched — or the request itself at a plain one: what a signed
     * link made for the plain address is checked against, as an edition is
     * the same page.
     */
    public static function atPlainAddress(Request $request): Request
    {
        $mounted = $request->attributes->get(self::MOUNTED);

        if (! is_array($mounted) || ! is_string($mounted['plain'] ?? null)) {
            return $request;
        }

        $copy = $request->duplicate();
        $copy->server->set('REQUEST_URI', $mounted['plain']);

        return $copy;
    }

    /**
     * The page found, the server's REQUEST_URI is the address as it came in
     * again: the plain path was only for the route cache to match, and a copy
     * of the request made from here on — a form request, duplicate() — names
     * the same full address as the request itself.
     */
    public static function routed(Request $request): void
    {
        $mounted = $request->attributes->get(self::MOUNTED);

        if (is_array($mounted) && is_string($mounted['uri'] ?? null)) {
            $request->server->set('REQUEST_URI', $mounted['uri']);
        }
    }

    /** Back to plain once the response is out: whatever this process does next — a test's next request — is no edition. */
    public function terminate(Request $request, Response $response): void
    {
        $mounted = $request->attributes->get(self::MOUNTED);

        if (is_array($mounted) && is_string($mounted['code'] ?? null) && is_string($mounted['uri'] ?? null)) {
            // The request itself too: the URL generator still holds it, and would start from its prefixed root.
            (function (string $code): void {
                /** @var Request $this */
                $this->baseUrl = substr((string) $this->baseUrl, 0, -strlen('/'.$code));
                $this->pathInfo = null;
            })->call($request, $mounted['code']);
            $request->server->set('REQUEST_URI', $mounted['uri']);
            $request->attributes->remove(self::MOUNTED);
        }

        $this->prefix->use(null);
        URL::forceRootUrl(null);
    }

    private function mount(Request $request, string $code): void
    {
        $root = $request->getSchemeAndHttpHost().$request->getBaseUrl();
        $uri = $request->getRequestUri();
        $query = (string) $request->server->get('QUERY_STRING', '');

        // Symfony keeps the base URL and the path it leaves; both are read again from these.
        $base = (function (string $code): string {
            /** @var Request $this */
            $base = $this->baseUrl ?? $this->prepareBaseUrl();
            $this->baseUrl = $base.'/'.$code;
            $this->pathInfo = null;

            return $base;
        })->call($request, $code);

        // A copy of the request is read from the server's variables again, and the route cache matches one
        // (CompiledRouteCollection): they name the plain path until the page is found (routed()), so the copy finds
        // the page this request does.
        $plain = $base.$request->getPathInfo().($query !== '' ? '?'.$query : '');
        $request->server->set('REQUEST_URI', $plain);

        $request->attributes->set(self::MOUNTED, ['code' => $code, 'uri' => $uri, 'plain' => $plain]);
        $this->prefix->use($code);
        URL::forceRootUrl($root);
    }

    /** The request as its plain address, the prefix it came with taken off: no edition, and no redirect. */
    private function servePlain(Request $request, string $code): void
    {
        $query = (string) $request->server->get('QUERY_STRING', '');
        $plain = $this->prefix->strip($request->getPathInfo()).($query !== '' ? '?'.$query : '');

        $uri = (function (string $plain): string {
            /** @var Request $this */
            $this->requestUri = ($this->baseUrl ?? $this->prepareBaseUrl()).$plain;
            $this->pathInfo = null;

            return $this->requestUri;
        })->call($request, $plain);

        $request->server->set('REQUEST_URI', $uri);
        $request->attributes->set(self::SERVED_PLAIN, $code);
    }
}
