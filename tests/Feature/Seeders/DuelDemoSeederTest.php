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
use Database\Seeders\Support\DecidedPostPairs;
use Illuminate\Database\Query\Builder;

/*
 * The Duel demo: a Duel added to the demo game "Trust Your Taste" — made
 * first when it isn't there — the way an administrator would add one, with
 * guests' plays of it for its Analytics.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->admin = User::factory()->admin()->create(['email' => 'admin@rateguru.test']);
});

/** Posts the crowd decided between, two to a pair: fifty make the twenty-five pairs the Duel needs. */
function duelDemoPosts(int $count = 50): void
{
    foreach (range(1, $count) as $n) {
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
        ->and(GameDuel::query()->count())->toBeGreaterThan(0);

    // Guests reached the gate, and each who said Not now was shown it first, in that play, as on the game page.
    $dismissed = GameEvent::query()->where('type', GameEventType::GateDismissed);
    $unseen = (clone $dismissed)->whereNotExists(fn (Builder $view) => $view->from('game_events as views')
        ->whereColumn('views.attempt_id', 'game_events.attempt_id')
        ->where('views.type', GameEventType::GateViewed->value)
        ->whereColumn('views.id', '<', 'game_events.id'));

    expect(GameEvent::query()->where('type', GameEventType::GateViewed)->count())->toBeGreaterThan(0)
        ->and($dismissed->count())->toBeGreaterThan(0)
        ->and($unseen->count())->toBe(0);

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

it('adds no Duel, nor a game, with one pair fewer than it needs', function () {
    duelDemoPosts(48);
    expect(DecidedPostPairs::take(25))->toHaveCount(24);

    $this->seed(DuelDemoSeeder::class);

    expect(Game::query()->where('slug', GamesDemoSeeder::SLUG)->exists())->toBeFalse()
        ->and(GameDuel::query()->exists())->toBeFalse();
});
