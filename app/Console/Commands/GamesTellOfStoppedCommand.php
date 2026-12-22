<?php

namespace App\Console\Commands;

use App\Enums\GameStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Game;
use App\Models\User;
use App\Notifications\GameStoppedNotification;
use App\Queries\Games\GamesLosingPostsQuery;
use App\Support\Games\GameLosingPosts;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tells the administrators, once, of each live game that stopped — for
 * everyone, or for guests or members alone — because a post it shows left the
 * site (docs/architecture/games.md). Swept rather than told where a post is
 * hidden: an author deletes a post too, and an account goes with its posts.
 */
final class GamesTellOfStoppedCommand extends Command
{
    protected $signature = 'games:tell-of-stopped';

    protected $description = 'Tell the administrators of live games that stopped because a post they show left the site.';

    public function handle(GamesLosingPostsQuery $query): int
    {
        $stopped = array_filter($query->lost($query->liveGameIds()), fn (GameLosingPosts $game): bool => $game->whom() !== null);

        // Playing again, or no longer live: the next stop is told anew.
        Game::query()->whereNotNull('stopped_told_at')->whereKeyNot(array_keys($stopped))->toBase()->update(['stopped_told_at' => null]);

        $administrators = self::administrators();
        $told = 0;

        // Nobody to tell yet is told once there is someone.
        foreach ($administrators->isEmpty() ? [] : $stopped as $gameId => $game) {
            // Claimed before it is sent: two runs at once tell of it once.
            $claimed = Game::query()->whereKey($gameId)->where('status', GameStatus::Live)->whereNull('stopped_told_at')->toBase()->update(['stopped_told_at' => now()]);

            if ($claimed !== 1) {
                continue;
            }

            try {
                Notification::send($administrators, new GameStoppedNotification($game));
                $told++;
            } catch (Throwable $exception) {
                // Not told: let go of, so that the next run tells it.
                Game::query()->whereKey($gameId)->toBase()->update(['stopped_told_at' => null]);
                report($exception);
            }
        }

        $this->info("Told of {$told} stopped games.");

        return self::SUCCESS;
    }

    /** @return Collection<int, User> */
    private static function administrators(): Collection
    {
        return User::query()
            ->where('role', UserRole::Admin)
            ->where('status', UserStatus::Active)
            ->get()
            ->filter(fn (User $admin): bool => trim((string) $admin->email) !== '')
            ->unique('email')
            ->values();
    }
}
