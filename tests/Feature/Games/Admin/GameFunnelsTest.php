<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\UserRole;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Filament\Resources\Games\Pages\GameAnalytics;
use App\Livewire\Admin\FunnelEditor;
use App\Livewire\Admin\GameFunnels;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\User;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 * The funnels and goals of Analytics with a step in a game, listed under the
 * game's own analytics: those narrowed to it first, then those of any game;
 * how many entered and got to the end in the page's days; each opening on its
 * own screen, and a new one with the game begun in the editor.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true, 'analytics.row_min_denominator' => 3]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->game = Game::factory()->create(['internal_name' => 'Lakes of Norway']);
    readMoments();
});

/** The list of a game over some days, its figures not read yet. */
function gameFunnels(Game $game, array $with = []): mixed
{
    return Livewire::test(GameFunnels::class, ['gameId' => $game->id, 'period' => '', 'from' => '2026-11-08', 'to' => '2026-11-14', ...$with]);
}

/** Every figure of the list read, as the browser asks for them. */
function readGameFunnels(mixed $list): mixed
{
    for ($requests = 0; $list->viewData('waiting') > 0; $requests++) {
        expect($requests)->toBeLessThan(20);
        $list->call('readNext');
    }

    return $list;
}

/** A step narrowed to a game. */
function inGame(FunnelStepType $type, Game $game, array $narrowed = []): FunnelStep
{
    return FunnelStep::of($type, ['game' => $game->id, ...$narrowed]);
}

it('lists what has a step in the game, then what has one in any, and nothing else', function () {
    $other = Game::factory()->create();
    keptFunnel('Any game to sign-up', [FunnelStepType::GameStarted, FunnelStepType::SignedUp]);
    keptFunnel('This game to sign-up', [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp]);
    keptFunnel('Another game', [inGame(FunnelStepType::GameStarted, $other), FunnelStepType::SignedUp]);
    keptFunnel('No game at all');
    keptFunnel('Put away', [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp], ['archived_at' => now()]);
    keptFunnel('Any, then this one', [FunnelStepType::GameStarted, inGame(FunnelStepType::RoundReached, $this->game, ['at' => 3])], ['is_goal' => true]);
    // One that can't be read any more has no steps to speak of.
    Funnel::query()->forceCreate(['name' => 'Broken', 'definition' => ['steps' => [['type' => 'no_such']]], 'is_goal' => false, 'lock_version' => 1]);

    $list = gameFunnels($this->game);
    expect(array_map(fn (array $row): array => [$row['name'], $row['own'], $row['goal']], $list->viewData('rows')))->toBe([
        ['Any, then this one', true, true],
        ['This game to sign-up', true, false],
        ['Any game to sign-up', false, false],
    ]);
    $list->assertSee(['This game', 'Any game', 'Started a game', 'Goal'])->assertDontSee(['Another game', 'No game at all', 'Put away', 'Broken']);
});

it('reads how many entered and got to the end after it is drawn, of the page’s days', function () {
    $funnel = keptFunnel('To sign-up', [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp]);
    foreach (range(1, 4) as $person) {
        moment($person, AnalyticsStep::GameStarted, '10 10:00', ['subject' => $this->game->id]);
    }
    moment(1, AnalyticsStep::SignedUp, '10 10:20');
    // Before the days, and in another game.
    moment(9, AnalyticsStep::GameStarted, '05 10:00', ['subject' => $this->game->id]);
    moment(8, AnalyticsStep::GameStarted, '10 10:00', ['subject' => $this->game->id + 1]);

    $list = gameFunnels($this->game);
    expect($list->viewData('rows')[0]['figures'])->toBe(['state' => 'reading'])->and($list->viewData('waiting'))->toBe(1);

    $list = readGameFunnels($list)->assertSee(['08 Nov — 14 Nov 2026', 'Figures read 12:00 UTC']);
    expect($list->viewData('rows')[0]['figures'])->toMatchArray(['state' => 'read', 'entered' => '4', 'converted' => '1', 'share' => '25.0%'])
        ->and($list->viewData('rows')[0]['href'])->toBe(GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'funnel' => $funnel->id, 'from' => '2026-11-08', 'to' => '2026-11-14']));

    // Kept for whoever looks next.
    expect(gameFunnels($this->game)->viewData('rows')[0]['figures'])->toMatchArray(['state' => 'read', 'entered' => '4']);
});

it('counts the latest days of a stretch longer than Analytics reads, and says so', function () {
    keptFunnel('To sign-up', [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp]);
    moment(1, AnalyticsStep::GameStarted, '10 10:00', ['subject' => $this->game->id]);

    $list = readGameFunnels(gameFunnels($this->game, ['from' => '2026-01-01', 'to' => '2026-11-14']))
        ->assertSee('Of those who entered 14 Aug — 14 Nov 2026, the latest 93 of the days chosen: Analytics reads no more at a time.');
    expect($list->viewData('rows')[0])->figures->toMatchArray(['state' => 'read', 'entered' => '1'])->href->toContain('from=2026-08-14', 'to=2026-11-14')
        ->and($list->viewData('newUrl'))->toContain('from=2026-08-14');

    // As many as it reads, or a stretch it knows by name: nothing to say.
    gameFunnels($this->game, ['from' => '2026-08-14'])->assertDontSee('the latest');
    gameFunnels($this->game, ['period' => '30d', 'from' => '', 'to' => ''])->assertSee('01 Nov — 30 Nov 2026')->assertDontSee('the latest');
});

it('counts again what could not be counted, when asked', function () {
    keptFunnel('To sign-up', [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp]);
    moment(1, AnalyticsStep::GameStarted, '10 10:00', ['subject' => $this->game->id]);
    $list = gameFunnels($this->game);

    $fails = true;
    Exceptions::fake();
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        throw_if($fails && str_contains($query->sql, 'analytics_moments'), new RuntimeException('Too long.'));
    });
    $list = readGameFunnels($list)->assertSee('Not counted');
    $fails = false;

    expect(readGameFunnels($list->call('refreshFigures'))->assertDontSee('Not counted')->viewData('rows')[0]['figures'])->toMatchArray(['state' => 'read', 'entered' => '1']);
});

it('says that there is none, that nothing can be counted for now, and shows a few first', function () {
    gameFunnels($this->game)->assertSee(['No funnel has this game yet', 'New funnel with this game']);

    foreach (range(1, GameFunnels::PAGE + 2) as $n) {
        keptFunnel('Funnel '.$n, [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp]);
    }

    $list = gameFunnels($this->game)->assertSee('Show more · 2 left');
    expect($list->viewData('rows'))->toHaveCount(GameFunnels::PAGE);
    expect($list->call('showMore')->assertDontSee('Show more')->viewData('rows'))->toHaveCount(GameFunnels::PAGE + 2);

    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    $list = gameFunnels($this->game)->assertSee('nothing can be counted for now');
    expect($list->viewData('rows')[0]['figures'])->toBe(['state' => 'none'])->and($list->viewData('waiting'))->toBe(0);
});

it('reads as many queries however many funnels have the game', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        gameFunnels($this->game);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    keptFunnel('First', [inGame(FunnelStepType::GameStarted, $this->game), FunnelStepType::SignedUp]);
    $few = $queries();
    foreach (range(1, 8) as $n) {
        keptFunnel('Funnel '.$n, [inGame(FunnelStepType::GameStarted, $this->game), FunnelStep::of(FunnelStepType::PostOpened, ['post' => $n])]);
    }

    // The posts' names are one read more, whatever their number.
    expect($queries())->toBeLessThanOrEqual($few + 1);
});

it('stands under the game’s own analytics and those of Growth, of the same days, while Funnels are on', function () {
    $game = publishableGameDraft(3, $this->admin);
    liveGame($game);
    keptFunnel('To sign-up', [inGame(FunnelStepType::GameStarted, $game['game']), FunnelStepType::SignedUp]);
    $own = fn (): mixed => Livewire::withQueryParams(['from' => '2026-11-08', 'to' => '2026-11-14'])->test(GameAnalytics::class, ['record' => $game['game']->getRouteKey()]);

    $own()->assertSeeLivewire(GameFunnels::class)->assertSee(['Funnels and goals with this game', 'To sign-up', '08 Nov — 14 Nov 2026']);
    Livewire::withQueryParams(['tab' => 'games', 'game' => $game['game']->id, 'from' => '2026-11-08', 'to' => '2026-11-14'])->test(GrowthAnalyticsPage::class)->call('load')
        ->assertSeeLivewire(GameFunnels::class)->assertSee(['Funnels and goals with this game', 'To sign-up']);

    config(['analytics.funnels.enabled' => false]);
    $own()->assertDontSee('Funnels and goals with this game');
});

it('begins a funnel with the game in the editor, which the address asks for', function () {
    Livewire::withQueryParams(['tab' => 'funnels', 'build' => 'game-'.$this->game->id])->test(GrowthAnalyticsPage::class)->call('load')
        ->assertSet('build', 'game-'.$this->game->id)->assertSeeLivewire(FunnelEditor::class)->assertSee('Lakes of Norway');
    // None there, or no number: nothing opens.
    foreach (['game-'.($this->game->id + 1), 'game-0', 'game-x'] as $build) {
        Livewire::withQueryParams(['tab' => 'funnels', 'build' => $build])->test(GrowthAnalyticsPage::class)->call('load')->assertDontSeeLivewire(FunnelEditor::class);
    }

    $build = fn (): mixed => Livewire::test(FunnelEditor::class, ['build' => 'game-'.$this->game->id, 'period' => '30d']);
    $build()->assertSee(['New funnel', 'From the page of “Lakes of Norway”'])->assertSet('name', 'Lakes of Norway → sign-up')->assertViewHas('canSave', true)
        ->call('save')->assertHasNoErrors();
    expect(Funnel::query()->whereNull('built_in')->sole())
        ->definition->toMatchArray(['steps' => [['type' => 'game_started', 'game' => $this->game->id], ['type' => 'result_seen', 'game' => $this->game->id], ['type' => 'signed_up']], 'order' => 'in_order', 'window' => 'week'])
        ->name->toBe('Lakes of Norway → sign-up');

    // The next one has a name of its own, and a long name still fits.
    $build()->assertSet('name', 'Lakes of Norway → sign-up 2');
    $this->game->forceFill(['internal_name' => str_repeat('L', 120)])->save();
    $build()->call('save')->assertHasNoErrors();
});

it('gives a second funnel a name of its own though the game’s has spaces no funnel’s is kept with', function () {
    $this->game->forceFill(['internal_name' => 'Lakes  of Norway'])->save();
    $build = fn (): mixed => Livewire::test(FunnelEditor::class, ['build' => 'game-'.$this->game->id, 'period' => '30d']);

    $build()->assertSet('name', 'Lakes of Norway → sign-up')->call('save')->assertHasNoErrors();
    $build()->assertSet('name', 'Lakes of Norway → sign-up 2')->call('save')->assertHasNoErrors();
});

it('goes by way of the third round, or the middle one of a game too short for it', function (int $rounds, int $at) {
    $draft = publishableGameDraft($rounds, $this->admin);
    liveGame($draft);
    $editor = Livewire::test(FunnelEditor::class, ['build' => 'game-'.$draft['game']->id, 'period' => '30d']);

    $steps = array_map(fn (string $key): array => $editor->get('steps')[$key], $editor->get('keys'));

    expect(array_column($steps, 'type'))->toBe(['game_started', 'round_reached', 'result_seen', 'signed_up'])->and((int) $steps[1]['at'])->toBe($at);
})->with([[7, 3], [3, 2]]);

it('answers only who may open Analytics, every request asking again', function () {
    $list = gameFunnels($this->game);
    $this->admin->forceFill(['role' => UserRole::Moderator])->save();
    $list->call('$refresh')->assertForbidden();
});
