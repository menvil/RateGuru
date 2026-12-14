<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\MarkPushOpenedAction;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where opening a push leads first: its open is counted, the session keeps
 * which push brought its person — what they do next is credited to it —
 * and they go on to the page the push is about. Signed, so a link nobody
 * was sent counts nothing; only the first open marks a session, so a link
 * passed on credits nobody else's visit to the push; only ever onward to a
 * path of this site.
 */
final class OpenPushController extends Controller
{
    public const string SESSION_KEY = 'push.opened';

    /** How long the mark waits for the page the push leads to: the redirects on the way, never a later visit of the session. */
    public const int MARK_SECONDS = 120;

    public function __invoke(Request $request, int $delivery, MarkPushOpenedAction $mark): RedirectResponse
    {
        $opened = $mark->handle($delivery);

        if ($opened === null) {
            return redirect('/');
        }

        if ($opened['first']) {
            // The kind too: the visit it starts is a notification's, of this kind (CaptureTrafficArrival).
            $request->session()->put(self::SESSION_KEY, ['delivery' => $delivery, 'kind' => $opened['kind'], 'at' => now()->getTimestamp()]);
        }

        return redirect(self::onward($opened['path']));
    }

    /** A path of this site — one slash, then anything but a second one — or the home page. */
    public static function onward(string $path): string
    {
        return preg_match('#\A/(?![/\\\\])[^\x00-\x20\x7f]*\z#', $path) === 1 ? $path : '/';
    }
}
