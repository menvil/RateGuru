<?php

namespace App\Queries\Games;

use App\Enums\GameAttemptStatus;
use App\Enums\UserRole;
use App\Models\AccountBrowser;
use App\Models\GameAttempt;
use App\Models\GameVersion;
use App\Models\User;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotPersona;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * How many players a result beats, as "better than N%": the version's
 * Personas on its main set, as frozen with it, and every person who
 * completed the game on that same main set in any of its versions with as
 * many scoring rounds — so every result counts out of the same — each
 * person once, at their best, the player among them. Only players count:
 * accounts with the player role, and guests' browsers no account has
 * signed in on, so nobody counts twice.
 *
 * Said only when it is worth saying: with at least ten results to compare
 * against, and the player ahead of more than half of them — never all of
 * them, as the player is one of the players. Counted without reading each
 * person's attempts: a person the result beats is one with no attempt as
 * good, so the beaten are everyone less those who reached it. A version's
 * figures are kept for ten minutes per result.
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

        // A result shown to someone who isn't counted — staff, a preview — still can't beat everyone.
        return $total >= self::FEWEST && $beaten * 2 > $total ? min(99, intdiv($beaten * 100, $total)) : null;
    }

    /** @return array{0: int, 1: int} the results beaten, and all of them */
    private function count(GameVersion $version, GameVersionSnapshot $snapshot, int $matches): array
    {
        $personas = array_map(fn (SnapshotPersona $persona): int => $persona->matches($snapshot->rounds), $snapshot->personas);
        $versions = $this->comparable($version, $snapshot);
        $everyone = $this->people($this->played($versions));
        $reached = $this->people($this->played($versions)->where('matches', '>=', $matches));

        return [
            $everyone - $reached + count(array_filter($personas, fn (int $theirs): bool => $theirs < $matches)),
            $everyone + count($personas),
        ];
    }

    /**
     * The completed attempts of the game on the version's main set, in any of
     * its versions with the same number of scoring rounds as this one.
     *
     * @param  list<int>  $versionIds
     * @return Builder<GameAttempt>
     */
    private function played(array $versionIds): Builder
    {
        return GameAttempt::query()
            ->whereIn('version_id', $versionIds)
            ->where('status', GameAttemptStatus::Completed)
            ->whereNotNull('matches');
    }

    /**
     * The versions whose results compare with this one's: the same main set,
     * the same number of scoring rounds — 3 matches out of 5 and 3 out of 10
     * are not the same result, so a longer or shorter version is left out.
     *
     * @return list<int>
     */
    private function comparable(GameVersion $version, GameVersionSnapshot $snapshot): array
    {
        // Publish writes a version's scoring rounds beside its snapshot, so no other version's snapshot is read here.
        return GameVersion::query()
            ->where('game_id', $version->game_id)
            ->where('content_set_id', $version->content_set_id)
            ->where(fn (Builder $versions) => $versions->whereKey($version->id)->orWhere('scored_round_count', $snapshot->scoredRoundCount()))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * The players behind these attempts: accounts with the player role, and
     * guests' browsers no account has signed in on.
     *
     * @param  Builder<GameAttempt>  $attempts
     */
    private function people(Builder $attempts): int
    {
        return (clone $attempts)->whereIn('user_id', User::query()->select('id')->where('role', UserRole::User->value))->distinct()->count('user_id')
            + (clone $attempts)->whereNull('user_id')->whereNotIn('visitor_hash', AccountBrowser::query()->select('visitor_hash'))->distinct()->count('visitor_hash');
    }
}
