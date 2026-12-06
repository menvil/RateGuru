<?php

use App\Enums\GameFlowStepType;
use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\ProjectSettings;
use App\Models\User;
use Database\Seeders\LockedResultGameDemoSeeder;

/**
 * The sign-up demo game is built like Trust Your Taste, its Full Result
 * keeping the result from guests until they sign up — the score and the
 * title shown before it, its own headline — and only once.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    User::factory()->admin()->create(['email' => 'admin@rateguru.test']);
});

it('builds, publishes and opens a game whose result waits for an account, the lock showing the score and the title', function () {
    foreach ([[900, 100], [850, 150], [800, 200], [750, 250], [700, 300], [400, 600], [350, 650], [300, 700], [250, 750], [200, 800]] as [$up, $down]) {
        gamePost($up, $down);
    }

    $this->seed(LockedResultGameDemoSeeder::class);

    $game = Game::query()->where('slug', LockedResultGameDemoSeeder::SLUG)->sole();
    $result = collect(GameVersion::query()->where('game_id', $game->id)->sole()->read()->flowSteps())->first(fn ($step) => $step->type === GameFlowStepType::FullResult);

    expect($game->status)->toBe(GameStatus::Live)
        ->and($result->hidesResult())->toBeTrue()
        ->and($result->lockShowsScore())->toBeTrue()
        ->and($result->lockShowsProfile())->toBeTrue()
        ->and($result->text('locked_title'))->toBe('Your result is ready');

    $this->seed(LockedResultGameDemoSeeder::class);

    expect(Game::query()->count())->toBe(1)->and(GameVersion::query()->count())->toBe(1);
});
