<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\MarkPushSubscriptionSeenAction;
use App\Actions\Push\SavePushSubscriptionAction;
use App\Actions\Push\UnsubscribeFromPushAction;
use App\Exceptions\Push\PushSubscriptionRefusedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Push\IdentifyPushSubscriptionRequest;
use App\Http\Requests\Push\SubscribeToPushRequest;
use App\Models\User;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSessionSubscriptions;
use App\Support\Push\PushSubscriptionInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the site's script (resources/js/push.js) says about this browser's
 * subscription (docs/architecture/push.md, "Subscriptions"): it subscribed,
 * it was seen, it turned notifications off. Guests and members alike; the
 * browser is kept with a subscription only while it lets the site measure.
 */
final class PushSubscriptionController extends Controller
{
    public function store(SubscribeToPushRequest $request, SavePushSubscriptionAction $save, PushServiceHosts $hosts): JsonResponse
    {
        $input = PushSubscriptionInput::read($request->validated('subscription'), $request->validated('timezone'), $hosts, (string) config('push.default_timezone'));

        if ($input === null) {
            return response()->json(['message' => __('push.refused')], 422);
        }

        try {
            $kept = $save->handle($this->user($request), $input, app()->getLocale(), (string) $request->userAgent(), (bool) ($request->validated('standalone') ?? false), (string) $request->validated('key'), $this->browser($request, issuing: true));
            PushSessionSubscriptions::remember($request, (int) $kept->id);
        } catch (PushSubscriptionRefusedException) {
            return response()->json(['message' => __('push.refused')], 409);
        }

        return response()->json(['subscribed' => true]);
    }

    /** Whether the subscription was found: the page remembers having said so only then, and says it again otherwise. */
    public function seen(IdentifyPushSubscriptionRequest $request, MarkPushSubscriptionSeenAction $seen): JsonResponse
    {
        $found = $seen->handle((string) $request->validated('endpoint'), (string) $request->validated('auth'), $this->user($request), app()->getLocale(), $this->browser($request, issuing: false), (bool) ($request->validated('standalone') ?? false), $request->validated('timezone'));

        if ($found !== null) {
            PushSessionSubscriptions::remember($request, $found);
        }

        return response()->json(['found' => $found !== null]);
    }

    public function destroy(IdentifyPushSubscriptionRequest $request, UnsubscribeFromPushAction $unsubscribe): Response
    {
        $unsubscribe->handle((string) $request->validated('endpoint'), (string) $request->validated('auth'));

        return response()->noContent();
    }

    private function user(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * The browser, by its visitor cookie, only while it lets the site
     * measure. Subscribing gives a browser without one its cookie; the daily
     * seen, sent from every page in the background, never does — one sent
     * beside a turn of the measurement switch would give it a year.
     */
    private function browser(Request $request, bool $issuing): ?string
    {
        if (MeasurementChoice::isOff($request)) {
            return null;
        }

        $visitors = new GameVisitorResolver($request);

        return $issuing ? $visitors->ensureBrowserHash() : $visitors->browserHash();
    }
}
