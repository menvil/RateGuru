<?php

namespace App\Support\Seo;

use App\Support\Settings\ResolvedProjectSettings;

/**
 * What the site is, for search engines, on its home page: its name and
 * address (WebSite) and the organisation behind it with its logo
 * (Organization), as schema.org JSON-LD. Encoded so nothing in the site's
 * name can close the script it is printed in.
 */
final class SiteStructuredData
{
    public static function json(ResolvedProjectSettings $settings): string
    {
        $name = $settings->siteName();
        $home = url('/');

        return (string) json_encode([
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => $name,
                'url' => $home,
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'Organization',
                'name' => $name,
                'url' => $home,
                'logo' => asset('android-chrome-512x512.png'),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }
}
