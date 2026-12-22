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
use Illuminate\Support\Facades\Notification;

/**
 * Tells the administrators, once, of each live game that stopped because a
 * post it shows left the site (docs/architecture/games.md). Swept rather than
 * told where a post is hidden: an author deletes a post too, an account goes
 * with its posts, and whoever hides one has been told already in the dialog.
 */
final class GamesTellOfStoppedCommand extends Command
{
    protected $signature = 'games:tell-of-stopped';

    protected $description = 'Tell the administrators of live games that stopped because a post they show left the site.';

    public function handle(GamesLosingPostsQuery $query): int
    {
        $stopped = array_filter($query->lost($query->liveGameIds()), fn (GameLosingPosts $game): bool => $game->stops);

        // Playing again, or no longer live: the next stop is told anew.
        Game::query()->whereNotNull('stopped_told_at')->whereKeyNot(array_keys($stopped))->toBase()->update(['stopped_told_at' => null]);

        $told = 0;

        foreach ($stopped as $gameId => $game) {
            // Claimed before it is sent: two runs at once tell of it once.
            $claimed = Game::query()->whereKey($gameId)->where('status', GameStatus::Live)->whereNull('stopped_told_at')->toBase()->update(['stopped_told_at' => now()]);

            if ($claimed === 1) {
                Notification::send(self::administrators(), new GameStoppedNotification($game));
                $told++;
            }
        }

        $this->info("Told of {$told} stopped games.");

        return self::SUCCESS;
    }

    /** @return iterable<User> */
    private static function administrators(): iterable
    {
        return User::query()
            ->where('role', UserRole::Admin)
            ->where('status', UserStatus::Active)
            ->get()
            ->filter(fn (User $admin): bool => trim((string) $admin->email) !== '')
            ->unique('email');
    }
}
