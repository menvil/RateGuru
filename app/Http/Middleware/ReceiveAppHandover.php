<?php

namespace App\Http\Middleware;

use App\Actions\Push\RedeemAppHandoverAction;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * An iPhone's Home Screen app, started for the first time with a hand-over
 * code (docs/architecture/push.md, "Installing the app"): it takes Safari's
 * place — the visitor token its games and waiting votes are kept by, the
 * cookie choices and the language — and goes on to the same address without
 * the code. Never the session or a sign-in. Only a start the browser made
 * by itself — no other site led there (`Sec-Fetch-Site` none, or not sent)
 * — and only into a browser with no visitor token of its own: a link with
 * someone's code, passed on, plants nothing. A code is taken only on the
 * kind of Apple device it was made on. A code that is spent, out of time,
 * unknown or for another kind of device only goes on without it.
 */
final class ReceiveAppHandover
{
    public function __construct(private readonly RedeemAppHandoverAction $redeem) {}

    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->query('handover');

        // Only the app's start address carries one: the manifest itself is asked for with it too.
        if (! $request->isMethod('GET') || $code === null || $request->query('source') !== 'app') {
            return $next($request);
        }

        $onward = redirect($request->fullUrlWithoutQuery(['handover']));
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        $fresh = preg_match('/\A[A-Za-z0-9]{40}\z/', (string) $request->cookie((string) config('games.visitor_cookie.name'))) !== 1;

        if (! is_string($code) || ! $fresh || ($fetchSite !== null && $fetchSite !== 'none')) {
            return $onward;
        }

        $payload = $this->redeem->handle($code, AppHandoverCode::deviceFamily($request->userAgent()), CarbonImmutable::now());

        return $payload === null ? $onward : $this->takeOver($request, $onward, $payload);
    }

    /** @param  array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null}  $payload */
    private function takeOver(Request $request, RedirectResponse $onward, array $payload): RedirectResponse
    {
        $visitorCookie = (string) config('games.visitor_cookie.name');
        $off = $payload['measurement'] === 'off';
        $token = $payload['visitor'];

        if (is_string($token) && preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1) {
            // Measurement off keeps the token for the session alone, as the browser did.
            $onward->withCookie(Cookie::make($visitorCookie, $token, $off ? 0 : (int) config('games.visitor_cookie.lifetime_minutes'), httpOnly: true, sameSite: 'lax'));
        }

        if ($off) {
            $onward->withCookie(Cookie::make(MeasurementChoice::MEASUREMENT_COOKIE, 'off', MeasurementChoice::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));
        }

        if ($payload['notice'] !== null && ! MeasurementChoice::noticeSeen($request)) {
            $onward->withCookie(Cookie::make(MeasurementChoice::NOTICE_COOKIE, '1', MeasurementChoice::LIFETIME_MINUTES, httpOnly: false, sameSite: 'lax'));
        }

        if (is_string($payload['locale']) && array_key_exists($payload['locale'], (array) config('locales.supported')) && $request->cookie('locale') === null) {
            $onward->withCookie(Cookie::make('locale', $payload['locale'], 60 * 24 * 365, httpOnly: true, sameSite: 'lax'));
        }

        return $onward;
    }
}
