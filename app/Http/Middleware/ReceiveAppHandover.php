<?php

namespace App\Http\Middleware;

use App\Support\Push\AppHandoverCode;
use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An iPhone's Home Screen app, started for the first time with a hand-over
 * code (docs/architecture/push.md, "Installing the app"). The start address
 * draws a page that hands the code in (`POST /app/handover/take`) only when
 * it runs as the installed app; a browser tab, which a link someone passed
 * on opens in, goes on to the same address without the code. Only a start
 * the browser made by itself — no other site led there (`Sec-Fetch-Site`
 * none, or not sent) — and only in a browser with no visitor token of its
 * own; anything else goes on without the code at once.
 */
final class ReceiveAppHandover
{
    public function __construct(private readonly ProjectSettingsManager $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->query('handover');

        // Only the app's start address carries one: the manifest itself is asked for with it too.
        if (! $request->isMethod('GET') || $code === null || $request->query('source') !== 'app') {
            return $next($request);
        }

        $onward = $request->fullUrlWithoutQuery(['handover']);
        $fetchSite = $request->headers->get('Sec-Fetch-Site');

        if (! is_string($code) || ! AppHandoverCode::looksValid($code) || ! self::fresh($request) || ($fetchSite !== null && $fetchSite !== 'none')) {
            return redirect($onward);
        }

        return response()
            ->view('app.handover', ['code' => $code, 'onward' => $onward, 'siteName' => $this->settings->current()->siteName()])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Whether the browser has no visitor token of its own: a code only ever fills an empty place. */
    public static function fresh(Request $request): bool
    {
        return preg_match('/\A[A-Za-z0-9]{40}\z/', (string) $request->cookie((string) config('games.visitor_cookie.name'))) !== 1;
    }
}
