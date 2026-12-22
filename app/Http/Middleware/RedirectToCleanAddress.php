<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a page asked for at a second address to its one address, for good
 * (301), so search engines keep one copy of it (docs/architecture/seo.md,
 * "One address per page"): through the front script (`/index.php`,
 * `/index.php/about`) and with a slash at its end (`/about/`). The query
 * stays exactly as it was sent — a signed link's signature reads it so — and
 * the address sent to is the path alone, on the host the page was asked on,
 * so no host a request names is kept by a browser for good. It starts with
 * exactly one slash: a browser reads `//name/…`, or `/\name/…`, as an
 * address on the host `name`, so whatever a request puts there would lead
 * the visitor off the site. Only a GET or HEAD is sent on: a form's POST is
 * answered where it was sent.
 */
final class RedirectToCleanAddress
{
    private const string FRONT_SCRIPT = '/index.php';

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $base = $request->getBaseUrl();
        $path = $request->getPathInfo();

        // The script's name is the base where the server says which script runs, and the path's start where it does not.
        if (str_ends_with($base, self::FRONT_SCRIPT)) {
            $root = substr($base, 0, -strlen(self::FRONT_SCRIPT));
        } elseif ($path === self::FRONT_SCRIPT || str_starts_with($path, self::FRONT_SCRIPT.'/')) {
            $root = $base;
            $path = substr($path, strlen(self::FRONT_SCRIPT));
        } else {
            $root = null;
        }

        $trailingSlash = strlen($path) > 1 && str_ends_with($path, '/');

        if ($root === null && ! $trailingSlash) {
            return $next($request);
        }

        // The path the site is installed at stays; only the script's name and the slashes at the end go.
        $address = ($root ?? $base).($trailingSlash ? rtrim($path, '/') : $path);
        $query = (string) $request->server->get('QUERY_STRING', '');

        return new RedirectResponse(
            '/'.ltrim($address, '/\\').($query !== '' ? '?'.$query : ''),
            Response::HTTP_MOVED_PERMANENTLY,
        );
    }
}
