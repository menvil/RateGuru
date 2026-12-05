<?php

use App\Actions\Games\CreateGameAction;
use App\Data\Games\GameGeneralData;
use App\Enums\GameEventType;
use App\Models\Game;
use App\Models\GameDuel;
use App\Models\GameEvent;
use App\Models\GameRoundPersonaPick;
use App\Models\ProjectSettings;
use App\Models\User;
use Database\Seeders\DuelDemoSeeder;
use Database\Seeders\GamesDemoSeeder;

/*
 * The Duel demo: a Duel added to the demo game "Trust Your Taste" — made
 * first when it isn't there — the way an administrator would add one, with
 * guests' plays of it for its Analytics.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->admin = User::factory()->admin()->create(['email' => 'admin@rateguru.test']);
});

/** Fifty posts the crowd decided between: twenty-five pairs. */
function duelDemoPosts(): void
{
    foreach (range(1, 50) as $n) {
        gamePost(100 + $n * 15, 900 - $n * 15);
    }
}

it('adds a Duel to the demo game, made first, with its Personas and guests\' plays', function () {
    duelDemoPosts();

    $this->seed(DuelDemoSeeder::class);

    $game = Game::query()->where('slug', GamesDemoSeeder::SLUG)->sole();
    $versions = $game->versions()->reorder('number')->get();

    expect($game->status->value)->toBe('live')
        ->and($game->contentSets()->count())->toBe(5)
        ->and($game->flows()->where('name', DuelDemoSeeder::FLOW)->count())->toBe(1)
        ->and($versions)->toHaveCount(2)
        ->and($versions[0]->read()->duel)->toBeNull()
        ->and($versions[1]->read()->duel?->rungs)->toHaveCount(3)
        ->and(array_column($versions[1]->read()->duel->rungs, 'target'))->toBe([2, 3, 4])
        ->and($versions[1]->read()->personas)->toHaveCount(30)
        ->and(User::query()->where('role', 'persona')->count())->toBe(40)
        ->and(GameRoundPersonaPick::query()->count())->toBeGreaterThan(0)
        ->and(GameDuel::query()->count())->toBeGreaterThan(0)
        // Every guest who said Not now to the gate was shown it first, as on the game page.
        ->and(GameEvent::query()->where('type', GameEventType::GateViewed)->distinct()->count('attempt_id'))
        ->toBeGreaterThanOrEqual(GameEvent::query()->where('type', GameEventType::GateDismissed)->distinct()->count('attempt_id'));

    // A second run changes nothing.
    $this->seed(DuelDemoSeeder::class);

    expect(Game::query()->where('slug', GamesDemoSeeder::SLUG)->count())->toBe(1)
        ->and($game->versions()->count())->toBe(2)
        ->and($game->flows()->where('name', DuelDemoSeeder::FLOW)->count())->toBe(1);
});

it('fills a demo game still empty, and keeps a version of it without the Duel', function () {
    duelDemoPosts();
    $game = app(CreateGameAction::class)->handle($this->admin, new GameGeneralData(
        title: 'Trust Your Taste',
        internalName: 'Trust Your Taste (demo)',
        slug: GamesDemoSeeder::SLUG,
        description: 'Pick the picture you think people liked more.',
    ));

    $this->seed(DuelDemoSeeder::class);

    $versions = $game->versions()->reorder('number')->get();

    expect(Game::query()->where('slug', GamesDemoSeeder::SLUG)->count())->toBe(1)
        ->and($versions)->toHaveCount(2)
        ->and($versions[0]->read()->rounds)->toHaveCount(5)
        ->and($versions[0]->read()->duel)->toBeNull()
        ->and($versions[1]->read()->duel?->rungs)->toHaveCount(3)
        ->and($game->fresh()->status->value)->toBe('live');
});

it('adds no Duel, nor a game, without posts enough for its pairs', function () {
    $this->seed(DuelDemoSeeder::class);

    expect(Game::query()->where('slug', GamesDemoSeeder::SLUG)->exists())->toBeFalse();
});
