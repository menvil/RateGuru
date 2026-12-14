<?php

namespace App\Http\Controllers;

use App\Http\Requests\SiteManifestRequest;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Http\JsonResponse;

/**
 * The web manifest, named after the project in its settings, as the browser
 * tab and the header name it: one repository serves projects of any name, so
 * a name written into a static public/ file would be wrong for all but one.
 * The icons it lists are the static ones in public/.
 *
 * Installed, the site opens on its feed with `source=app`, so an app's visits
 * tell themselves apart (docs/architecture/push.md, "Installing the app"). An
 * iPhone's Home Screen app starts with cookies of its own: while Safari shows
 * how to add the site, the page asks for this manifest with a hand-over code,
 * and the app's first start brings that code along to take the browser's
 * place (`ReceiveAppHandover`, on the start address only). Never cached, for that reason.
 */
final class SiteManifestController extends Controller
{
    public function __invoke(SiteManifestRequest $request, ProjectSettingsManager $settings): JsonResponse
    {
        $name = $settings->current()->siteName();
        $handover = $request->validated('handover');
        $start = ['source' => 'app', ...(is_string($handover) ? ['handover' => $handover] : [])];

        return response()->json(
            [
                'name' => $name,
                'short_name' => $name,
                // One app, whatever the address it was installed from.
                'id' => '/',
                'scope' => '/',
                'start_url' => route('feed', $start, absolute: false),
                'display' => 'standalone',
                'background_color' => '#FFFFFF',
                'theme_color' => '#FFFFFF',
                'icons' => [
                    ['src' => asset('android-chrome-192x192.png'), 'sizes' => '192x192', 'type' => 'image/png'],
                    ['src' => asset('android-chrome-512x512.png'), 'sizes' => '512x512', 'type' => 'image/png'],
                    ['src' => asset('android-chrome-maskable-512x512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ],
            ],
            headers: ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'private, no-store'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
