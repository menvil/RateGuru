<?php

namespace App\Http\Controllers\Privacy;

use App\Actions\Push\ForgetPushBrowserAction;
use App\Actions\Push\RevokeAppHandoverAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Privacy\MeasurementChoiceRequest;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Privacy\MeasurementChoice;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;

/**
 * Remembers the Cookies page's measurement switch for this browser and
 * applies it at once: turned off, the visitor cookie the browser already
 * holds is given back for the session alone, and the browser's push
 * subscriptions forget it; turned on again, the cookie is given back for its
 * usual year. Either way a Home Screen app hand-over code the session made
 * is taken back. Nothing is stored about the visitor — the choice lives in
 * the browser's own cookie.
 */
final class MeasurementChoiceController extends Controller
{
    public function __invoke(MeasurementChoiceRequest $request, GameVisitorResolver $visitors): Response
    {
        $measuring = $request->safe()->boolean('measuring');

        Cookie::queue($measuring
            ? Cookie::forget(MeasurementChoice::MEASUREMENT_COOKIE)
            : Cookie::make(MeasurementChoice::MEASUREMENT_COOKIE, 'off', MeasurementChoice::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));

        $visitors->keepFor($measuring);

        // Measurement off: no push subscription leads back to this browser any more (docs/architecture/push.md).
        if (! $measuring) {
            app(ForgetPushBrowserAction::class)->handle($visitors->browserHash());
        }

        // A hand-over code made before carries the choice as it was: taken back, either way.
        app(RevokeAppHandoverAction::class)->handle($request->session(), CarbonImmutable::now());

        return response()->noContent();
    }
}
