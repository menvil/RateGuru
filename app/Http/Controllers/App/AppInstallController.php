<?php

namespace App\Http\Controllers\App;

use App\Actions\Push\IssueAppHandoverAction;
use App\Actions\Push\RecordAppOpenAction;
use App\Actions\Push\RedeemAppHandoverAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Push\AppPlatformRequest;
use App\Http\Requests\Push\TakeAppHandoverRequest;
use App\Models\User;
use App\Queries\Push\AppInstallQuery;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Push\AppHandoverCode;
use App\Support\Push\AppHandoverCookies;
use App\Support\Push\AppHandoverPayload;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What the site's script says and asks about installing it
 * (docs/architecture/push.md, "Installing the app"): whether this person has
 * the app, a hand-over code for the Home Screen app Safari is about to add,
 * the code handed in by that app on its first start, and that the installed
 * app opened.
 */
final class AppInstallController extends Controller
{
    public function installed(AppPlatformRequest $request, AppInstallQuery $installs): JsonResponse
    {
        $user = $request->user();

        return response()->json(['installed' => $installs->has($user instanceof User ? (int) $user->id : null, (new GameVisitorResolver($request))->browserHash(), $request->platform(), CarbonImmutable::now())]);
    }

    /** Only the browser's own token and cookie choices, and only where the site offers to be installed or asks from the Home Screen. */
    public function handover(Request $request, IssueAppHandoverAction $issue): JsonResponse
    {
        $user = $request->user();
        $now = CarbonImmutable::now();
        $code = $issue->handle($user instanceof User ? $user : null, AppHandoverCode::deviceFamily($request->userAgent()), AppHandoverPayload::of($request), $now);

        if ($code !== null) {
            AppHandoverCode::remember($request->session(), $code, $now);
        }

        return response()->json(['code' => $code]);
    }

    /**
     * The Home Screen app's first start hands its code in, from the page
     * `ReceiveAppHandover` drew: it takes Safari's place — the visitor token
     * its games and waiting votes are kept by, the cookie choices and the
     * language — never the session or a sign-in, and only in a browser with
     * no visitor token of its own, on the kind of Apple device the code was
     * made on. A code that is spent, out of time, unknown or for another kind
     * of device only goes on without it.
     */
    public function take(TakeAppHandoverRequest $request, RedeemAppHandoverAction $redeem): RedirectResponse
    {
        $onward = redirect(route('feed', ['source' => 'app'], false));
        $code = $request->code();
        $payload = $code === null ? null : $redeem->handle($code, AppHandoverCode::deviceFamily($request->userAgent()), CarbonImmutable::now());

        return $payload === null ? $onward : AppHandoverCookies::onto($onward, $request, $payload);
    }

    /**
     * Whether the site has today's open, and whether this browser lets it
     * measure: a page tells an open the site didn't keep again on its next
     * page, or, with measurement off, once it is turned back on.
     */
    public function opened(AppPlatformRequest $request, RecordAppOpenAction $record): JsonResponse
    {
        $user = $request->user();
        $measured = ! MeasurementChoice::isOff($request);
        $recorded = $measured
            && $record->handle($user instanceof User ? (int) $user->id : null, (new GameVisitorResolver($request))->browserHash(), $request->platform(), CarbonImmutable::now());

        return response()->json(['recorded' => $recorded, 'measured' => $measured]);
    }
}
