<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\MarkPushShownAction;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * Where a service worker says it showed a push. Signed with the push's own
 * address, so nobody can mark a push they were not sent; outside the web
 * middleware, so it neither starts a session nor counts as a visit — a push
 * arriving is not its person coming back (routes/push.php).
 */
final class PushShownReceiptController extends Controller
{
    public function __invoke(int $delivery, MarkPushShownAction $mark): Response
    {
        $mark->handle($delivery);

        return response()->noContent();
    }
}
