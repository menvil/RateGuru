<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\RenewPushSubscriptionAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Push\RenewPushSubscriptionRequest;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSubscriptionInput;
use Illuminate\Http\Response;

/**
 * Where the service worker says the browser replaced its subscription
 * (routes/push.php): no session and no CSRF token — a worker has neither —
 * the old subscription's auth secret standing for both.
 */
final class RenewPushSubscriptionController extends Controller
{
    public function __invoke(RenewPushSubscriptionRequest $request, RenewPushSubscriptionAction $renew, PushServiceHosts $hosts): Response
    {
        $fresh = PushSubscriptionInput::read($request->validated('subscription'), null, $hosts, (string) config('push.default_timezone'));

        if ($fresh !== null) {
            $renew->handle((string) $request->validated('old.endpoint'), (string) $request->validated('old.auth'), $fresh);
        }

        return response()->noContent();
    }
}
