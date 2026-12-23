<?php

namespace App\Support;

/** The site's scheme, host and port, as a browser names the page a request to another host comes from. */
final class SiteOrigin
{
    public static function current(): string
    {
        $url = parse_url((string) config('app.url'));
        $scheme = strtolower($url['scheme'] ?? 'https');
        $port = $url['port'] ?? null;

        // The scheme's own port is never said.
        return $scheme.'://'.strtolower($url['host'] ?? 'localhost').($port === null || $port === (['http' => 80, 'https' => 443][$scheme] ?? null) ? '' : ":{$port}");
    }
}
