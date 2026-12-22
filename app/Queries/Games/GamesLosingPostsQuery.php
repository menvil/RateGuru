<?php

namespace App\Queries\Games;

use App\Enums\GameStatus;
use App\Enums\GameVersionStatus;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\GameVersionPost;
use App\Support\Games\GameLosingPosts;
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
        $playing = $this->traffic->versionsInTraffic(self::gameIds($versions));

        return self::byGame(
            $versions->filter(fn (GameVersion $version): bool => in_array((int) $version->id, $playing[(int) $version->game_id] ?? [], true)),
            fn (GameVersion $version): array => $postIds,
            fn (int $gameId, array $lost): bool => array_diff($playing[$gameId], $lost) === [],
        );
    }

    /**
     * What these games have lost already, each game's versions in traffic
     * that show a post no longer on the site, by game id; a game that has
     * lost none is left out.
     *
     * @param  list<int>  $gameIds
     * @return array<int, GameLosingPosts>
     */
    public function lost(array $gameIds): array
    {
        ['playing' => $playing, 'lost' => $lost] = $this->traffic->trafficNow($gameIds);
        $versions = GameVersion::query()->whereKey(array_merge(...array_values($lost)))->with('game')->orderBy('number')->get();
        $gone = GameVersionPost::query()
            ->whereIn('version_id', $versions->modelKeys())
            ->whereDoesntHave('post', fn (Builder $post) => $post->published())
            ->get()
            ->groupBy('version_id');

        $games = self::byGame(
            $versions,
            fn (GameVersion $version): array => $gone->get($version->id)?->pluck('post_id')->map(fn (mixed $id): int => (int) $id)->all() ?? [],
            fn (int $gameId): bool => $playing[$gameId] === [],
        );

        return array_combine(array_map(fn (GameLosingPosts $game): int => $game->gameId, $games), $games);
    }

    /** @return list<int> every live game */
    public function liveGameIds(): array
    {
        return Game::query()->where('status', GameStatus::Live)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * @param  Collection<int, GameVersion>  $versions  the versions lost
     * @param  callable(GameVersion): list<int>  $posts  the posts each is lost for
     * @param  callable(int, list<int>): bool  $stops  whether a game that loses these versions has none left
     * @return list<GameLosingPosts>
     */
    private static function byGame(Collection $versions, callable $posts, callable $stops): array
    {
        return $versions->groupBy('game_id')
            ->map(fn (Collection $ofGame, int $gameId): GameLosingPosts => new GameLosingPosts(
                gameId: $gameId,
                title: (string) $ofGame->first()?->game?->title,
                versions: $ofGame->map(fn (GameVersion $version): string => $version->label())->values()->all(),
                pairs: $ofGame->flatMap(fn (GameVersion $version): array => $version->read()->roundsShowing($posts($version)))->unique()->sort()->values()->all(),
                stops: $stops($gameId, array_map(intval(...), $ofGame->modelKeys())),
            ))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, GameVersion>  $versions
     * @return list<int>
     */
    private static function gameIds(Collection $versions): array
    {
        return $versions->pluck('game_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }
}
