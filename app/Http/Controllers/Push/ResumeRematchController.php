<?php

namespace App\Http\Controllers\Push;

use App\Actions\Push\ResumeRematchAction;
use App\Http\Controllers\Controller;
use App\Support\Games\Play\GameVisitorResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** A rematch push's signed link: on to the game, the lost attempt resumed when it is this browser's (docs/architecture/push.md, "Duel pushes"). */
final class ResumeRematchController extends Controller
{
    public function __invoke(Request $request, string $attempt, ResumeRematchAction $resume): RedirectResponse
    {
        $userId = $request->user()?->getAuthIdentifier();
        $slug = $resume->handle($attempt, is_numeric($userId) ? (int) $userId : null, (new GameVisitorResolver($request))->browserHash(), $request->session(), CarbonImmutable::now());

        return redirect($slug === null ? '/' : route('games.play', ['slug' => $slug], false));
    }
}
