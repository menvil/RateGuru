<?php

namespace App\Http\Controllers\LiveUpdates;

use App\Http\Controllers\Controller;
use App\Http\Requests\LiveUpdates\AuthorizeLiveChannelRequest;
use App\Models\User;
use App\Queries\Notifications\BellNoticesQuery;
use App\Support\LiveUpdates\LiveUpdates;
use Illuminate\Http\JsonResponse;

/**
 * Lets a signed-in member's page listen to their own channel. The answer carries the count as well: a page asks each
 * time it connects, so what happened while it was not connected needs no request of its own.
 */
final class AuthorizeLiveChannelController extends Controller
{
    public function __invoke(AuthorizeLiveChannelRequest $request, LiveUpdates $live, BellNoticesQuery $notices): JsonResponse
    {
        $member = $request->user();
        abort_unless($member instanceof User, 401);
        abort_unless($live->isOn(), 404);

        return response()->json([...$live->authorize($request), 'unread' => $notices->unreadCount($member)]);
    }
}
