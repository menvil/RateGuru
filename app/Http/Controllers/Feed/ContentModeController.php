<?php

namespace App\Http\Controllers\Feed;

use App\Http\Controllers\Controller;
use App\Http\Requests\Feed\ContentModeRequest;
use App\Models\User;
use App\Support\Feed\ContentModePreference;
use Illuminate\Http\Response;

/**
 * Which posts the feed shows, chosen in a switcher on any page
 * (x-content-mode-switcher, resources/js/switchers.js): kept in this browser
 * and, for a member, on their account (ContentModePreference). The page tells
 * its feed once this has answered.
 */
final class ContentModeController extends Controller
{
    public function __invoke(ContentModeRequest $request, ContentModePreference $preference): Response
    {
        $user = $request->user();
        $preference->choose($request->mode(), $user instanceof User ? $user : null);

        return response()->noContent();
    }
}
