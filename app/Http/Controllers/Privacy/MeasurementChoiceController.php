<?php

namespace App\Http\Controllers\Privacy;

use App\Actions\Push\ForgetPushBrowserAction;
use App\Actions\Push\RevokeAppHandoverAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Privacy\MeasurementChoiceRequest;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Privacy\MeasurementSwitchNote;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;

/**
 * Remembers the Cookies page's measurement switch for this browser and
 * applies it at once: turned off, the visitor cookie the browser already
 * holds is given back for the session alone, and the browser's push
 * subscriptions forget it; turned on again, the cookie is given back for its
 * usual year. Either way the Home Screen app hand-over codes made for the
 * browser are taken back. The choice lives in the browser's own cookie;
 * nothing is kept about the visitor but, for a few minutes, which way the
 * switch went under the browser's hash (MeasurementSwitchNote), so a request
 * on its way with the cookies from before leaves nothing behind.
 */
final class MeasurementChoiceController extends Controller
{
    public function __invoke(MeasurementChoiceRequest $request, GameVisitorResolver $visitors): Response
    {
        $measuring = $request->safe()->boolean('measuring');
        $browser = $visitors->browserHash();

        // Noted before anything is forgotten: a request with the cookies from before, still on its way, finds it once it
        // has written the browser down, and takes that back.
        if ($browser !== null) {
            MeasurementSwitchNote::note($browser, $measuring);
        }

        Cookie::queue($measuring
            ? Cookie::forget(MeasurementChoice::MEASUREMENT_COOKIE)
            : Cookie::make(MeasurementChoice::MEASUREMENT_COOKIE, 'off', MeasurementChoice::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));

        $visitors->keepFor($measuring);

        // Measurement off: no push subscription leads back to this browser any more (docs/architecture/push.md).
        if (! $measuring) {
            app(ForgetPushBrowserAction::class)->handle($browser);
        }

        // A hand-over code made before carries the choice as it was: taken back, either way.
        app(RevokeAppHandoverAction::class)->handle($request->session(), $browser, CarbonImmutable::now());

        return response()->noContent();
    }
}
