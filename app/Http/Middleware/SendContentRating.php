<?php

namespace App\Http\Middleware;

use App\Support\Seo\AdultContent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Labels a page that showed what is not safe for work in its headers too,
 * for the filters that read no page (AdultContent): once the page is drawn,
 * as only drawing it decides.
 */
final class SendContentRating
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (AdultContent::shown($request) && ! $response->headers->has(AdultContent::HEADER)) {
            $response->headers->set(AdultContent::HEADER, AdultContent::LABEL);
        }

        return $response;
    }
}
