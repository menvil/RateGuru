<?php

namespace App\Http\Controllers\Profile;

use App\Actions\Users\SetMemberTimezoneAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\MemberTimezoneRequest;
use App\Models\User;
use Illuminate\Http\Response;

/**
 * The time zone a signed-in member's browser names, sent by the page when it
 * differs from the one kept (resources/js/timezone.js); Engagement counts the
 * member's days in it (SetMemberTimezoneAction).
 */
final class MemberTimezoneController extends Controller
{
    public function __invoke(MemberTimezoneRequest $request, SetMemberTimezoneAction $timezones): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $timezones->handle($user, (string) $request->safe()->string('timezone'));

        return response()->noContent();
    }
}
