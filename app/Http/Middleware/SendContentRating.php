<?php

namespace App\Http\Middleware;

use App\Support\Seo\AdultContent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Labels a page that showed what is not safe for work (AdultContent) once it
 * is drawn whole — only drawing it decides, and a picture may be drawn after
 * the page's head is: in a `Rating` header, for the filters that read no
 * page, and in a `rating` meta tag in the head of an HTML page.
 */
final class SendContentRating
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! AdultContent::shown($request)) {
            return $response;
        }

        if (! $response->headers->has(AdultContent::HEADER)) {
            $response->headers->set(AdultContent::HEADER, AdultContent::LABEL);
        }

        $content = $response->getContent();

        if (is_string($content)
            && str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            && ! str_contains($content, '<meta name="rating"')
            && ($head = stripos($content, '</head>')) !== false) {
            $response->setContent(substr_replace($content, AdultContent::metaTag()."\n", $head, 0));
        }

        return $response;
    }
}
