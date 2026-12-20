<?php

namespace App\Http\Middleware;

use App\Support\Seo\Indexing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks search engines to leave a page out of their index, by header, so it
 * works the same for the site's layouts, Filament and any response that is
 * no page at all (Indexing).
 */
final class SendRobotsTag
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $directive = Indexing::directive($request, app()->isProduction());

        if ($directive !== null && ! $response->headers->has(Indexing::HEADER)) {
            $response->headers->set(Indexing::HEADER, $directive);
        }

        return $response;
    }
}
