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
 * was sent counts nothing; only ever onward to a path of this site.
 */
final class OpenPushController extends Controller
{
    public const string SESSION_KEY = 'push.opened';

    public function __invoke(Request $request, int $delivery, MarkPushOpenedAction $mark): RedirectResponse
    {
        $path = $mark->handle($delivery);

        if ($path === null) {
            return redirect('/');
        }

        $request->session()->put(self::SESSION_KEY, ['delivery' => $delivery, 'at' => now()->getTimestamp()]);

        return redirect(self::onward($path));
    }

    /** A path of this site — one slash, then anything but a second one — or the home page. */
    public static function onward(string $path): string
    {
        return preg_match('#\A/(?![/\\\\])[^\x00-\x20\x7f]*\z#', $path) === 1 ? $path : '/';
    }
}
