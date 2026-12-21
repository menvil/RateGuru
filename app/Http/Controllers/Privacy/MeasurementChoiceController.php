<?php

namespace App\Http\Controllers\Privacy;

use App\Actions\Privacy\SwitchMeasurementAction;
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
 * usual year. Either way the Home Screen app hand-over codes made for the
 * browser are taken back (SwitchMeasurementAction). The choice lives in the
 * browser's own cookie; nothing is kept about the visitor but, for a few
 * minutes, which way the switch went under the browser's hash
 * (MeasurementSwitchNote), so a request on its way with the cookies from
 * before leaves nothing behind.
 */
final class MeasurementChoiceController extends Controller
{
    public function __invoke(MeasurementChoiceRequest $request, GameVisitorResolver $visitors, SwitchMeasurementAction $switch): Response
    {
        $measuring = $request->safe()->boolean('measuring');

        // The server's side first: a switch that can't be turned there fails before the browser's cookies change.
        $switch->handle($visitors->browserHash(), $measuring, $request->session(), CarbonImmutable::now());

        Cookie::queue($measuring
            ? Cookie::forget(MeasurementChoice::MEASUREMENT_COOKIE)
            : Cookie::make(MeasurementChoice::MEASUREMENT_COOKIE, 'off', MeasurementChoice::LIFETIME_MINUTES, httpOnly: true, sameSite: 'lax'));

        $visitors->keepFor($measuring);

        return response()->noContent();
    }
}
