<?php

namespace App\Http\Controllers\LiveUpdates;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Queries\Notifications\BellNoticesQuery;
use App\Support\LiveUpdates\LiveUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * How many notices the signed-in member has not read, and which is the newest, for a page that makes sure by itself.
 * The answer names whose count it is: another account may have signed in on this browser since the page was opened.
 */
final class UnreadNoticesController extends Controller
{
    public function __invoke(Request $request, LiveUpdates $live, BellNoticesQuery $notices): JsonResponse
    {
        $member = $request->user();
        abort_unless($member instanceof User, 401);
        abort_unless($live->isOn(), 404);

        return response()->json([
            ...$notices->unreadNow($member),
            'newest' => BellNoticesQuery::stampOfAll($notices->newestUnread($member)),
            'channel' => $live->channelOf($member),
        ]);
    }
}
