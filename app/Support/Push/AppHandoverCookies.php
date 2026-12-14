<?php

namespace App\Support\Push;

use App\Support\Privacy\MeasurementChoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * What a taken hand-over code sets in the Home Screen app
 * (docs/architecture/push.md, "Installing the app"): Safari's visitor token —
 * for the session alone when measurement is off in Safari or in the app —
 * its cookie choices and its language, never over a choice the app already
 * made.
 */
final class AppHandoverCookies
{
    /** @param  array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null}  $payload */
    public static function onto(RedirectResponse $onward, Request $request, array $payload): RedirectResponse
    {
        // Either side's opt-out holds: Safari's, or one the app already made before it held a token.
        $off = $payload['measurement'] === 'off' || MeasurementChoice::isOff($request);
        $token = $payload['visitor'];

        if (is_string($token) && preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1) {
            $onward->withCookie(Cookie::make((string) config('games.visitor_cookie.name'), $token, $off ? 0 : (int) config('games.visitor_cookie.lifetime_minutes'), httpOnly: true, sameSite: 'lax'));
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
