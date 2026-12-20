<?php

namespace App\Actions\Push;

use App\Models\GameAttempt;
use App\Queries\Push\DuelPushFactsQuery;
use App\Support\Games\Play\GameSessionAttempts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Where a rematch push's link leads (docs/architecture/push.md, "Duel
 * pushes"): the game, with the lost attempt resumed when the link is signed
 * and still in time, the rematch still on offer — its loss the attempt's last
 * fight, its rival left with rematches — and the attempt this browser's: the
 * guest's own by their visitor cookie, or the signed-in person's. A member's
 * attempt asks a signed-out browser to sign in first, and the link, kept as
 * where to go after, proves it then. Anyone else, a forwarded link say, and a
 * link out of time reach the game as any visit does, the lost attempt not let
 * back in.
 */
final class ResumeRematchAction
{
    public function __construct(private readonly DuelPushFactsQuery $duels) {}

    /**
     * @return array{slug: string, locale: ?string, signIn: bool}|null the game, the language it was played in — told only
     *                                                                 to its own player, by a signed link — and whether to
     *                                                                 sign in first; null when the attempt is gone
     */
    public function handle(string $publicId, bool $signed, ?int $userId, ?string $browserHash, Session $session, CarbonImmutable $now): ?array
    {
        $attempt = GameAttempt::query()->where('public_id', $publicId)->with('game:id,slug')->first();

        if ($attempt === null) {
            return null;
        }

        if (! $signed) {
            return ['slug' => $attempt->game->slug, 'locale' => null, 'signIn' => false];
        }

        $theirs = $attempt->user_id !== null
            ? $userId !== null && $attempt->user_id === $userId
            : $browserHash !== null && $attempt->visitor_hash !== null && hash_equals($attempt->visitor_hash, $browserHash);

        if ($theirs && $this->duels->rematchOpen($attempt)) {
            GameSessionAttempts::remember($session, $attempt->public_id);
            GameSessionAttempts::grantResume($session, $attempt->public_id, $now);
        }

        // Its language only to its own player: an attempt's id alone, or someone else's browser, learns nothing of it.
        return ['slug' => $attempt->game->slug, 'locale' => $theirs ? $attempt->locale : null, 'signIn' => $attempt->user_id !== null && $userId === null];
    }
}
