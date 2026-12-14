<?php

namespace App\Support\Push;

use App\Support\Privacy\MeasurementChoice;
use Illuminate\Http\Request;

/**
 * What a hand-over code carries from this browser (docs/architecture/push.md,
 * "Installing the app"): its own visitor token, its measurement and cookie
 * notice choices and its chosen language, read from its cookies — never its
 * session or a sign-in.
 */
final class AppHandoverPayload
{
    /** @return array{visitor: string|null, measurement: string|null, notice: string|null, locale: string|null} */
    public static function of(Request $request): array
    {
        $token = $request->cookie((string) config('games.visitor_cookie.name'));
        $locale = $request->cookie('locale');

        return [
            'visitor' => is_string($token) && preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1 ? $token : null,
            'measurement' => MeasurementChoice::isOff($request) ? 'off' : null,
            'notice' => MeasurementChoice::noticeSeen($request) ? '1' : null,
            'locale' => is_string($locale) && array_key_exists($locale, (array) config('locales.supported')) ? $locale : null,
        ];
    }
}
