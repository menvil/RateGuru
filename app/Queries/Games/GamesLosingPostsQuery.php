<?php

namespace App\Queries\Games;

use App\Enums\GameAudience;
use App\Enums\GameStatus;
use App\Enums\GameVersionStatus;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\GameVersionPost;
use App\Support\Games\GameLosingPosts;
use App\Support\Games\LostGameVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The live games that posts leaving the site take from players. A published
 * version is frozen, so one that shows a post no longer published cannot be
 * given to anyone (GameTrafficQuery): asked before a post is hidden, so
 * whoever hides it knows, and of the games already stopped, so whoever runs
 * them does.
 */
final readonly class GamesLosingPostsQuery
{
    public function __construct(
        private GameTrafficQuery $traffic,
    ) {}

    /**
     * What the live games would lose, were these posts to leave the site now.
     * A version already lost to another post is not lost again.
     *
     * @param  list<int>  $postIds
     * @return list<GameLosingPosts>
     */
    public function ifTheyLeft(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }

        $versions = GameVersion::query()
            ->whereIn('id', GameVersionPost::query()->whereIn('post_id', $postIds)->select('version_id'))
            ->where('status', GameVersionStatus::Active)
            ->whereHas('game', fn (Builder $game) => $game->where('status', GameStatus::Live))
            ->with('game')
            ->orderBy('number')
            ->get();

        if ($versions->isEmpty()) {
            return [];
        }

        $shares = $this->traffic->sharesNow($versions->pluck('game_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all());
        $gone = $this->traffic->unplayableVersionIds(self::inTraffic($shares));

        return array_values($this->losses($versions, $shares, $gone, fn (): array => $postIds));
    }

    /**
     * What these live games have lost already, by game id: their versions in
     * traffic that show a post no longer on the site. A game that has lost
     * none is left out.
     *
     * @param  list<int>  $gameIds
     * @return array<int, GameLosingPosts>
     */
    public function lost(array $gameIds): array
    {
        $shares = $this->traffic->sharesNow($gameIds);
        $lost = $this->traffic->unplayableVersionIds(self::inTraffic($shares));

        if ($lost === []) {
            return [];
        }

        $posts = GameVersionPost::query()
            ->whereIn('version_id', $lost)
            ->whereDoesntHave('post', fn (Builder $post) => $post->published())
            ->get()
            ->groupBy('version_id');

        return $this->losses(
            GameVersion::query()->whereKey($lost)->with('game')->orderBy('number')->get(),
            $shares,
            [],
            fn (GameVersion $version): array => $posts->get($version->id)?->pluck('post_id')->map(fn (mixed $id): int => (int) $id)->values()->all() ?? [],
        );
    }

    /** @return list<int> every live game */
    public function liveGameIds(): array
    {
        return Game::query()->where('status', GameStatus::Live)->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
    }

    /**
     * @param  Collection<int, GameVersion>  $versions  those lost, wherever they have a share
     * @param  array<int, array{any: list<int>, everyone: array<string, list<int>>}>  $shares  by game
     * @param  list<int>  $gone  the versions nobody was given before
     * @param  callable(GameVersion): list<int>  $posts  the posts a version is lost for
     * @return array<int, GameLosingPosts> by game
     */
    private function losses(Collection $versions, array $shares, array $gone, callable $posts): array
    {
        $losses = [];

        foreach ($versions->groupBy('game_id') as $gameId => $ofGame) {
            ['any' => $any, 'everyone' => $everyone] = $shares[(int) $gameId];
            $lost = $ofGame->filter(fn (GameVersion $version): bool => in_array((int) $version->id, array_diff($any, $gone), true));

            if ($lost->isEmpty()) {
                continue;
            }

            $lostIds = array_map(intval(...), $lost->modelKeys());
            // Whom the game is played by is everyone's shares, as whether it may be live at all (hasPlayableTraffic()):
            // a split for one source keeps nobody else playing.
            $had = array_filter(GameAudience::cases(), fn (GameAudience $audience): bool => array_diff($everyone[$audience->value] ?? [], $gone) !== []);
            $left = array_filter($had, fn (GameAudience $audience): bool => array_diff($everyone[$audience->value] ?? [], $gone, $lostIds) !== []);

            $losses[(int) $gameId] = new GameLosingPosts(
                gameId: (int) $gameId,
                title: (string) $lost->first()->game?->title,
                versions: $lost->map(fn (GameVersion $version): LostGameVersion => new LostGameVersion(
                    label: $version->label(),
                    contentSetId: (int) $version->content_set_id,
                    pairs: $version->read()->roundsShowing($posts($version)),
                    duelSetId: $version->read()->duelSetShowing($posts($version)),
                ))->values()->all(),
                audiences: array_values(array_filter($had, fn (GameAudience $audience): bool => ! in_array($audience, $left, true))),
                stops: $had !== [] && $left === [],
            );
        }

        return $losses;
    }

    /**
     * @param  array<int, array{any: list<int>, everyone: array<string, list<int>>}>  $shares
     * @return list<int>
     */
    private static function inTraffic(array $shares): array
    {
        return array_values(array_unique(array_merge(...array_column($shares, 'any'))));
    }
}
