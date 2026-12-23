<?php

namespace App\Http\Controllers\LiveUpdates;

use App\Http\Controllers\Controller;
use App\Http\Requests\LiveUpdates\AuthorizeLiveChannelRequest;
use App\Models\User;
use App\Support\LiveUpdates\LiveUpdates;
use Illuminate\Http\JsonResponse;

/**
 * Lets a signed-in member's page listen to their own channel.
 */
final class AuthorizeLiveChannelController extends Controller
{
    public function __invoke(AuthorizeLiveChannelRequest $request, LiveUpdates $live): JsonResponse
    {
        $member = $request->user();
        abort_unless($member instanceof User, 401);
        abort_unless($live->isOn(), 404);

        return response()->json($live->authorize($member, $request->validated('channel_name'), $request->validated('socket_id')));
    }
}
