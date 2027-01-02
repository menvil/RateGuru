<?php

namespace App\Http\Controllers\Profile;

use App\Actions\Users\UpdateThemePreferenceAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\MemberThemeRequest;
use App\Models\User;
use Illuminate\Http\Response;

/**
 * The theme a signed-in member turned the page to, kept on their account so
 * another browser they sign in on shows it (x-theme-switcher,
 * resources/js/switchers.js). The page has shown it already.
 */
final class MemberThemeController extends Controller
{
    public function __invoke(MemberThemeRequest $request, UpdateThemePreferenceAction $preferences): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $preferences->handle($user, $request->theme());

        return response()->noContent();
    }
}
