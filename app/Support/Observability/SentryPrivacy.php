<?php

namespace App\Support\Observability;

use App\Support\Push\PushServiceHosts;
use Illuminate\Routing\Route;
use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * What Sentry is never sent of the request being served: its address beyond
 * its route — the route's template stands for the path, since a reset link's
 * token is part of it; a network's click ID rides in the query — its
 * referring page, which carries both, nor its body, where a comment or a
 * contact message would go with an error (the SDK reads no body:
 * config/sentry.php `max_request_body_size`). Nor what a Livewire component
 * held — a comment typed in, a search — which its breadcrumbs carry. Nor of
 * an outgoing request: the address beyond its path. The SDK records the query string and the fragment of every request
 * the application makes, and the application fetches addresses people paste
 * — a presigned image link, a share token — whose credentials live exactly
 * there — nor, for a push sent to a push service, its path either, which is
 * the token that reaches a device. Nor the value a unique-constraint violation names: masking the
 * query's bindings leaves the driver's own text, which repeats it.
 * NightwatchPrivacy strips the same for Nightwatch.
 *
 * Registered in config/sentry.php as callables, so `config:cache` keeps them.
 */
final class SentryPrivacy
{
    private const FILTERED = '[Filtered]';

    /** The data an outgoing request's breadcrumb and span carry beyond the path. */
    private const REQUEST_ADDRESS_DATA = ['http.query', 'http.fragment', 'url.full'];

    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        // A component's name and what happened to it say enough; what it held is the visitor's.
        if ($breadcrumb->getCategory() === 'livewire') {
            foreach (array_keys($breadcrumb->getMetadata()) as $key) {
                $breadcrumb = $breadcrumb->withoutMetadata($key);
            }

            return $breadcrumb;
        }

        foreach (self::REQUEST_ADDRESS_DATA as $key) {
            if (array_key_exists($key, $breadcrumb->getMetadata())) {
                $breadcrumb = $breadcrumb->withMetadata($key, self::FILTERED);
            }
        }

        $url = $breadcrumb->getMetadata()['url'] ?? null;

        if (is_string($url)) {
            $breadcrumb = $breadcrumb->withMetadata('url', PushServiceHosts::redacted($url));
        }

        return $breadcrumb;
    }

    public static function beforeSend(Event $event): Event
    {
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(UniqueViolationValue::redact($exception->getValue(), self::FILTERED));
        }

        // An error carries the trace of the transaction on the scope too — an unsampled request's among them — with its address.
        return self::withServedTraceOnly(self::withServedPathOnly($event));
    }

    public static function beforeSendTransaction(Event $event): Event
    {
        self::withServedTraceOnly(self::withServedPathOnly($event));

        foreach ($event->getSpans() as $span) {
            $data = $span->getData();
            $filtered = array_intersect_key($data, array_flip(self::REQUEST_ADDRESS_DATA));

            if ($filtered !== []) {
                $data = array_replace($data, array_fill_keys(array_keys($filtered), self::FILTERED));
                $span->setData($data);
            }

            if (is_string($data['url'] ?? null)) {
                $span->setData(array_replace($data, ['url' => PushServiceHosts::redacted($data['url'])]));
            }

            $description = $span->getDescription();

            // An outgoing request's span is described as its method and address: "POST https://…".
            if (is_string($description) && preg_match('#\A(\S+ )(https://\S+)\z#', $description, $parts) === 1) {
                $span->setDescription($parts[1].PushServiceHosts::redacted($parts[2]));
            }
        }

        return $event;
    }

    /** The trace's own address of the request being served, as far as its route. */
    private static function withServedTraceOnly(Event $event): Event
    {
        $trace = $event->getContexts()['trace'] ?? null;

        if (is_array($trace) && is_array($trace['data'] ?? null) && is_string($trace['data']['url'] ?? null)) {
            $trace['data']['url'] = self::servedPath($trace['data']['url']);
            $event->setContext('trace', $trace);
        }

        return $event;
    }

    /** The request being served, as far as its route: no query string, fragment, referring page or body. */
    private static function withServedPathOnly(Event $event): Event
    {
        $request = $event->getRequest();

        if ($request === []) {
            return $event;
        }

        if (is_string($request['url'] ?? null)) {
            $request['url'] = self::servedPath($request['url']);
        }

        if (is_array($request['headers'] ?? null)) {
            $request['headers'] = array_filter($request['headers'], fn (int|string $name): bool => strtolower((string) $name) !== 'referer', ARRAY_FILTER_USE_KEY);
        }

        unset($request['query_string'], $request['data']);
        $event->setRequest($request);

        return $event;
    }

    /**
     * An address of the request being served as Sentry keeps it: its scheme
     * and host, then the matched route's template — `/reset-password/{token}`,
     * never the token — or, with no route matched, its path; never a query or
     * fragment.
     */
    private static function servedPath(string $url): string
    {
        $route = app()->bound('request') ? app('request')->route() : null;
        $path = (string) preg_replace('/[?#].*$/s', '', $url);

        if (! $route instanceof Route) {
            return $path;
        }

        $origin = preg_match('#^[a-z][a-z0-9+.-]*://[^/]+#i', $path, $match) === 1 ? $match[0] : '';

        return $origin.'/'.ltrim($route->uri(), '/');
    }
}
