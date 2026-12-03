<?php

use App\Models\Game;
use App\Models\GameDuel;
use App\Models\GameRoundPersonaPick;
use App\Models\ProjectSettings;
use App\Models\User;
use Database\Seeders\DuelDemoSeeder;

/*
 * The Duel demo: a live game whose second version has a Duel, built from the
 * site's posts the way an administrator would build it, with guests' plays
 * of it for its Analytics.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    User::factory()->admin()->create(['email' => 'admin@rateguru.test']);
});

it('builds a live game with a Duel, its Personas and guests\' plays', function () {
    // Fifty posts the crowd decided between: twenty-five pairs.
    foreach (range(1, 50) as $n) {
        gamePost(100 + $n * 15, 900 - $n * 15);
    }

    $this->seed(DuelDemoSeeder::class);

    $game = Game::query()->where('slug', DuelDemoSeeder::SLUG)->sole();
    $duelVersion = $game->versions()->orderByDesc('number')->first();

    expect($game->status->value)->toBe('live')
        ->and($game->contentSets()->count())->toBe(5)
        ->and($duelVersion->read()->duel?->rungs)->toHaveCount(3)
        ->and(array_column($duelVersion->read()->duel->rungs, 'target'))->toBe([2, 3, 4])
        ->and($duelVersion->read()->personas)->toHaveCount(30)
        ->and(User::query()->where('role', 'persona')->count())->toBe(40)
        ->and(GameRoundPersonaPick::query()->count())->toBeGreaterThan(0)
        ->and(GameDuel::query()->count())->toBeGreaterThan(0);

    // A second run changes nothing.
    $this->seed(DuelDemoSeeder::class);

    expect(Game::query()->where('slug', DuelDemoSeeder::SLUG)->count())->toBe(1);
});

it('makes no game without posts enough for its pairs', function () {
    $this->seed(DuelDemoSeeder::class);

    expect(Game::query()->where('slug', DuelDemoSeeder::SLUG)->exists())->toBeFalse();
});
