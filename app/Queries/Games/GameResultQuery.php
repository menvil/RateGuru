<?php

namespace App\Queries\Games;

use App\Enums\GameAttemptStatus;
use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\GameAttempt;
use App\Models\GameVersion;
use App\Models\MediaAsset;
use App\Support\Games\Play\PlayerHandle;
use App\Support\Games\Snapshot\GameVersionSnapshot;
use App\Support\Games\Snapshot\SnapshotDuelSet;
use App\Support\Games\Snapshot\SnapshotProfile;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * A shared result: the game, the version it was played in, and the profile
 * it names, as that version froze it. A game still a draft has nothing to
 * share; an archived one still shows what was shared, as over. A player's
 * own result is found by their completed attempt, and names them while their
 * account is in good standing.
 */
final class GameResultQuery
{
    /**
     * The result, with the picture its preview shows — the profile's share
     * image, or the game's cover — and that picture's sizes.
     *
     * @return array{game: Game, version: GameVersion, profile: SnapshotProfile, image: ?MediaAsset}|null
     */
    public function find(string $slug, int $versionNumber, string $profileKey): ?array
    {
        return $this->found($slug, $versionNumber, fn (GameVersionSnapshot $snapshot): ?SnapshotProfile => $snapshot->profile($profileKey));
    }

    /**
     * A title won in a Duel's fight: a profile of one of the version's Duel
     * sets, by the set's id, with the picture its preview shows — the
     * profile's share image, or the game's cover.
     *
     * @return array{game: Game, version: GameVersion, profile: SnapshotProfile, image: ?MediaAsset}|null
     */
    public function findDuel(string $slug, int $versionNumber, int $setId, string $profileKey): ?array
    {
        return $this->found($slug, $versionNumber, fn (GameVersionSnapshot $snapshot): ?SnapshotProfile => $snapshot->duel?->set(SnapshotDuelSet::keyOf($setId))?->profile($profileKey));
    }

    /**
     * A version's profile, as the given lookup picks it from the version's
     * snapshot, with its picture: the profile's share image, or the game's
     * cover. None of a draft game.
     *
     * @param  Closure(GameVersionSnapshot): ?SnapshotProfile  $pick
     * @return array{game: Game, version: GameVersion, profile: SnapshotProfile, image: ?MediaAsset}|null
     */
    private function found(string $slug, int $versionNumber, Closure $pick): ?array
    {
        $game = Game::query()->where('slug', $slug)->where('status', '!=', GameStatus::Draft)->first();
        $version = $game?->versions()->where('number', $versionNumber)->first();
        $snapshot = $version?->read();
        $profile = $snapshot !== null ? $pick($snapshot) : null;

        if ($game === null || $version === null || $snapshot === null || $profile === null) {
            return null;
        }

        // The cover stands in for a share image gone to the bin too, as on the game's own result.
        $find = fn (?int $id): ?MediaAsset => $id !== null ? MediaAsset::query()->with('variants')->find($id) : null;

        return [
            'game' => $game,
            'version' => $version,
            'profile' => $profile,
            'image' => $find($profile->shareAssetId) ?? $find($snapshot->coverAssetId),
        ];
    }

    /**
     * A player's own result, by the public id of the completed attempt that
     * earned it: the result as find() reads it, the attempt, and the @handle
     * of its player — null once the account is no longer in good standing,
     * or for a guest's attempt nobody claimed.
     *
     * @return array{game: Game, version: GameVersion, profile: SnapshotProfile, image: ?MediaAsset, attempt: GameAttempt, player: ?string}|null
     */
    public function findPlayed(string $slug, string $attemptId): ?array
    {
        $attempt = GameAttempt::query()
            ->where('public_id', $attemptId)
            ->where('status', GameAttemptStatus::Completed)
            ->whereNotNull('profile_key')
            ->whereHas('game', fn (Builder $game) => $game->where('slug', $slug))
            ->with(['version', 'user'])
            ->first();

        if ($attempt === null) {
            return null;
        }

        $found = $this->find($slug, (int) $attempt->version->number, (string) $attempt->profile_key);

        return $found === null ? null : [...$found, 'attempt' => $attempt, 'player' => PlayerHandle::of($attempt->user)];
    }
}
