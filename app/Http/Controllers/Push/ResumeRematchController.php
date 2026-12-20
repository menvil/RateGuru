<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\ResumeRematchAction;
use App\Http\Controllers\Controller;
use App\Support\Games\Play\GameVisitorResolver;
use App\Support\Locale\LanguagePrefix;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A rematch push's link: on to the game, the lost attempt resumed when the
 * link is signed and in time and the attempt this browser's, or to sign in
 * first when it is a member's (docs/architecture/push.md, "Duel pushes"). A
 * link out of time still leads to the game: the push that opens it outlives
 * it.
 */
final class ResumeRematchController extends Controller
{
    public function __invoke(Request $request, string $attempt, ResumeRematchAction $resume): RedirectResponse
    {
        $userId = $request->user()?->getAuthIdentifier();
        $game = $resume->handle($attempt, $request->hasValidRelativeSignature(), is_numeric($userId) ? (int) $userId : null, (new GameVisitorResolver($request))->browserHash(), $request->session(), CarbonImmutable::now());

        // A sign-in takes longer than the notification's mark waits: a mark still waiting waits from now. One left
        // over from an earlier open, never spent, stays out of time.
        $mark = $request->session()->get(OpenPushController::SESSION_KEY);
        $waiting = is_array($mark) && ! isset($mark['arrived']) && is_int($mark['at'] ?? null) && $mark['at'] >= CarbonImmutable::now()->getTimestamp() - OpenPushController::MARK_SECONDS;

        if ($game !== null && $game['signIn'] && $waiting) {
            $request->session()->put(OpenPushController::SESSION_KEY, [...$mark, 'at' => CarbonImmutable::now()->getTimestamp() + 600]);
        }

        // Into the edition of the language the game was played in, as the push that led here was written in it.
        return app(LanguagePrefix::class)->within(is_string($game['locale'] ?? null) ? $game['locale'] : null, fn (): RedirectResponse => match (true) {
            $game === null => redirect('/'),
            // Back to this link once signed in, which then finds the attempt theirs.
            $game['signIn'] => redirect()->guest(route('login', absolute: false)),
            default => redirect(route('games.play', ['slug' => $game['slug']], false)),
        });
    }
}
