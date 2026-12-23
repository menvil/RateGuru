<?php

namespace App\Support;

/** The site's scheme, host and port, as a browser names the page a request to another host comes from. */
final class SiteOrigin
{
    public static function current(): string
    {
        $url = parse_url((string) config('app.url'));

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
