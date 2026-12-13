<?php

namespace App\Http\Controllers\App;

use App\Actions\Push\IssueAppHandoverAction;
use App\Actions\Push\RecordAppOpenAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Push\AppPlatformRequest;
use App\Models\User;
use App\Queries\Push\AppInstallQuery;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Push\AppHandoverCode;
use App\Support\Push\AppHandoverPayload;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the site's script says and asks about installing it
 * (docs/architecture/push.md, "Installing the app"): whether this person has
 * the app, a hand-over code for the Home Screen app Safari is about to add,
 * and that the installed app opened.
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

    public function opened(AppPlatformRequest $request, RecordAppOpenAction $record): Response
    {
        $user = $request->user();

        if (! MeasurementChoice::isOff($request)) {
            $record->handle($user instanceof User ? (int) $user->id : null, (new GameVisitorResolver($request))->browserHash(), $request->platform(), CarbonImmutable::now());
        }

        return response()->noContent();
    }
}
