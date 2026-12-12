<?php

namespace App\Actions\Push;

use App\Models\GameAttempt;
use App\Support\Games\Play\GameSessionAttempts;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Where a rematch push's signed link leads (docs/architecture/push.md, "Duel
 * pushes"): the game, with the lost attempt resumed when it is this
 * browser's — the guest's own by their visitor cookie, or the signed-in
 * person's. Anyone else, a forwarded link say, starts the game afresh.
 */
final class ResumeRematchAction
{
    /** @return string|null the game's slug, or null when the attempt is gone */
    public function handle(string $publicId, ?int $userId, ?string $browserHash, Session $session, CarbonImmutable $now): ?string
    {
        $attempt = GameAttempt::query()->where('public_id', $publicId)->with('game:id,slug')->first();

        if ($attempt === null) {
            return null;
        }

        $theirs = $attempt->user_id !== null
            ? $userId !== null && $attempt->user_id === $userId
            : $browserHash !== null && $attempt->visitor_hash !== null && hash_equals($attempt->visitor_hash, $browserHash);

        if ($theirs) {
            GameSessionAttempts::remember($session, $attempt->public_id);
            GameSessionAttempts::grantResume($session, $attempt->public_id, $now);
        }

        return $attempt->game->slug;
    }
}
