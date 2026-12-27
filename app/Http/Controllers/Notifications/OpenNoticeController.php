<?php

namespace App\Http\Controllers\Notifications;

use App\Actions\Notifications\ReadNoticesAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Queries\Notifications\BellNoticesQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A notice opened from the bell: read, and on to where it leads. An address of its own, so it is read whichever way it
 * is opened — a new tab too — which a script on a page being left could not promise. Gone meanwhile, it leads home.
 */
final class OpenNoticeController extends Controller
{
    public function __invoke(Request $request, string $notice, ReadNoticesAction $read): RedirectResponse
    {
        $member = $request->user();
        abort_unless($member instanceof User, 401);

        $opened = $read->one($member, $notice);
        $address = $opened === null ? null : BellNoticesQuery::address($opened, $member);

        return $address === null ? redirect()->route('feed') : redirect()->to($address);
    }
}
