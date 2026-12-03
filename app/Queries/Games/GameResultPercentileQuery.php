<?php

namespace App\Queries\Games;

use App\Enums\GameAttemptStatus;
use App\Enums\UserRole;
use App\Models\GameAttempt;
use App\Models\GameVersion;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotPersona;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * How many players a result beats, as "better than N%": the version's
 * Personas on its main set, as frozen with it, and every person who
 * completed the game on that same main set in any of its versions — each
 * person once, at their best, the player among them; staff and Personas
 * who played are left out. A person is an account, or a guest's browser
 * while their attempts are no account's.
 *
 * Said only when it is worth saying: with at least ten results to compare
 * against, and the player ahead of more than half of them. Counted without
 * reading each person's attempts: a person the result beats is one with no
 * attempt as good, so the beaten are everyone less those who reached it.
 * A version's figures are kept for ten minutes per result.
 */
final class GameResultPercentileQuery
{
    /** The fewest results a "better than" line stands on. */
    public const FEWEST = 10;

    private const KEEP_SECONDS = 600;

    /** The share of players the result beats, in whole percent; null when it isn't worth saying. */
    public function betterThan(GameVersion $version, GameVersionSnapshot $snapshot, int $matches): ?int
    {
        [$beaten, $total] = Cache::remember(
            "games:better-than:{$version->id}:{$matches}",
            self::KEEP_SECONDS,
            fn (): array => $this->count($version, $snapshot, $matches),
        );

        return $total >= self::FEWEST && $beaten * 2 > $total ? intdiv($beaten * 100, $total) : null;
    }

    /** @return array{0: int, 1: int} the results beaten, and all of them */
    private function count(GameVersion $version, GameVersionSnapshot $snapshot, int $matches): array
    {
        $personas = array_map(fn (SnapshotPersona $persona): int => $persona->matches($snapshot->rounds), $snapshot->personas);
        $everyone = $this->people($this->played($version));
        $reached = $this->people($this->played($version)->where('matches', '>=', $matches));

        return [
            $everyone - $reached + count(array_filter($personas, fn (int $theirs): bool => $theirs < $matches)),
            $everyone + count($personas),
        ];
    }

    /**
     * The completed attempts of the game on the version's main set, in any of
     * its versions, by players — no staff, no Persona.
     *
     * @return Builder<GameAttempt>
     */
    private function played(GameVersion $version): Builder
    {
        $versions = GameVersion::query()->where('game_id', $version->game_id)->where('content_set_id', $version->content_set_id)->select('id');

        return GameAttempt::query()
            ->whereIn('version_id', $versions)
            ->where('status', GameAttemptStatus::Completed)
            ->whereNotNull('matches')
            ->where(fn (Builder $player) => $player->whereNull('user_id')->orWhereHas('user', fn (Builder $user) => $user
                ->whereNull('role')
                ->orWhereNotIn('role', [UserRole::Persona->value, UserRole::Moderator->value, UserRole::Admin->value])));
    }

    /**
     * The people behind these attempts: the accounts, and the guests' browsers.
     *
     * @param  Builder<GameAttempt>  $attempts
     */
    private function people(Builder $attempts): int
    {
        return (clone $attempts)->whereNotNull('user_id')->distinct()->count('user_id')
            + (clone $attempts)->whereNull('user_id')->distinct()->count('visitor_hash');
    }
}
