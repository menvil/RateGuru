<?php

use App\Enums\TrafficStepValueMode;
use App\Filament\Pages\TrafficSourcesPage;
use App\Livewire\Admin\StepValuesByHand;
use App\Models\Game;
use App\Models\GameContentSet;
use App\Models\ProjectSettings;
use App\Models\TrafficStepValue;
use App\Models\User;
use App\Queries\Traffic\GameWorthQuery;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(3);
    liveGame($this->draft);
    $this->game = $this->draft['game'];
    $this->actingAs($this->draft['admin']);
});

it('sets a step of a game by hand, starting from what it is worth, changes it and takes it off', function () {
    finishedChanceRun(['g'.$this->game->id => ['opened' => ['chance' => 0.1, 'visitors' => 200], 'started' => ['chance' => 0.2, 'visitors' => 120]]], sliceAccounts: 40);

    $list = Livewire::test(StepValuesByHand::class)
        ->assertSee('None: every step is worth what is worked out for it.')
        ->call('add')
        ->assertSee('Choose the game first')
        ->set('game', (string) $this->game->id)
        ->assertSee('Round 3 answered · game finished')
        ->assertDontSee('Account confirmed')
        ->set('step', 'started')
        ->assertSet('value', '0.1000')
        ->set('value', '$0.03')
        ->set('note', 'Until the new network settles')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('step-value-set')
        ->assertDispatched('step-by-hand-closed')
        ->assertDispatched('rg-admin-toast', message: 'Game started of '.$this->game->title.' is set to $0.0300. Postbacks and fresh traffic use it from now on; finished periods keep their real outcomes.')
        ->assertSet('editing', false)
        ->assertSeeInOrder(['Game started', $this->game->title, $this->draft['admin']->name, 'Until the new network settles', '$0.0300', 'Always']);

    $value = TrafficStepValue::query()->sole();
    expect($value->value)->toBe('0.0300')->and($value->mode)->toBe(TrafficStepValueMode::Always)->and($value->note)->toBe('Until the new network settles');

    $list->call('change', $value->id)
        ->assertSet('value', '0.03')
        ->assertSet('note', 'Until the new network settles')
        ->assertSee('Worked out from the traffic: $0.100')
        ->set('value', '0.04')
        ->set('mode', 'thin')
        ->call('save')
        ->assertSeeInOrder(['$0.0400', 'Under 30 accounts']);

    expect($value->refresh()->value)->toBe('0.0400')->and($value->mode)->toBe(TrafficStepValueMode::Thin);

    $list->call('remove', $value->id)
        ->assertDispatched('rg-admin-toast', message: 'The value is taken off: the step is worked out from the traffic again.')
        ->assertSee('None: every step is worth what is worked out for it.');

    expect(TrafficStepValue::query()->count())->toBe(0);
});

it('refuses a value that is not a plain amount, rather than reading it as another one', function (string $typed) {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200']);

    Livewire::test(StepValuesByHand::class)
        ->call('change', $value->id)
        ->set('value', $typed)
        ->call('save')
        ->assertHasErrors('value')
        ->assertSet('editing', true);

    expect($value->fresh()->value)->toBe('0.0200');
})->with(['a negative amount' => '-0.03', 'scientific notation' => '1e2', 'a decimal comma' => '1,5', 'nothing' => '']);

it('never sets an account or a sign-in, a step the game hasn’t, or a step of no game', function (string $step) {
    Livewire::test(StepValuesByHand::class)
        ->call('add')
        ->set('game', (string) $this->game->id)
        ->set('step', $step)
        ->set('value', '0.03')
        ->call('save')
        ->assertHasErrors('step');

    Livewire::test(StepValuesByHand::class)->call('add')->set('value', '0.03')->call('save')->assertHasErrors('game');

    expect(TrafficStepValue::query()->count())->toBe(0);
})->with(['account', 'login', 'round_9', '']);

it('lists the values of every game together, by game and then in the order of its steps', function () {
    $other = publishableGameDraft(3);
    liveGame($other);
    $this->game->update(['title' => 'Beach']);
    $other['game']->update(['title' => 'Alps']);

    foreach ([[$this->game, 'completed'], [$this->game, 'started'], [$other['game'], 'email']] as [$game, $step]) {
        TrafficStepValue::factory()->create(['game_id' => $game->id, 'step' => $step]);
    }

    $rows = Livewire::test(StepValuesByHand::class)->viewData('rows');

    expect(array_map(fn (array $row): string => $row['game'].': '.$row['name'], $rows))
        ->toBe(['Alps: Email left', 'Beach: Game started', 'Beach: Round 3 answered · game finished']);
});

it('opens the step a game’s Value tab leads with: the value it has, or a new one', function () {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200']);

    Livewire::test(StepValuesByHand::class, ['open' => $this->game->id.'.started'])
        ->assertSet('changing', $value->id)
        ->assertSet('value', '0.02');

    Livewire::test(StepValuesByHand::class, ['open' => $this->game->id.'.email'])
        ->assertSet('changing', null)
        ->assertSet('editing', true)
        ->assertSet('game', (string) $this->game->id)
        ->assertSet('step', 'email');

    foreach (['', '999999.started', $this->game->id.'.account', $this->game->id.'.nothing', 'started'] as $open) {
        $list = Livewire::test(StepValuesByHand::class, ['open' => $open])->assertSet('editing', false);
        $open === '' ? $list->assertNotDispatched('step-by-hand-opened') : $list->assertDispatched('step-by-hand-opened', open: '');
    }

    Livewire::withQueryParams(['tab' => 'value', 'hand' => $this->game->id.'.started'])
        ->test(TrafficSourcesPage::class)
        ->assertSet('hand', $this->game->id.'.started')
        ->dispatch('step-by-hand-closed')
        ->assertSet('hand', '')
        // Another is opened from its line: the address opens that one.
        ->dispatch('step-by-hand-opened', open: $this->game->id.'.email')
        ->assertSet('hand', $this->game->id.'.email')
        ->dispatch('step-by-hand-opened', open: ['x'])
        ->assertSet('hand', '')
        ->set('hand', $this->game->id.'.email')
        ->call('showTab', 'report')
        ->assertSet('hand', '');

    Livewire::withQueryParams(['tab' => 'value', 'hand' => '<b>'])->test(TrafficSourcesPage::class)->assertSet('hand', '');
});

it('changes the value a step has rather than setting another over it', function () {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200', 'mode' => TrafficStepValueMode::Thin, 'note' => 'Agreed with Ann']);
    $said = 'This step has a value already: change it here.';

    Livewire::test(StepValuesByHand::class)->call('add')
        ->set('game', (string) $this->game->id)
        ->set('step', 'started')
        ->assertSet('changing', $value->id)
        ->assertSet('value', '0.02')
        ->assertSet('mode', 'thin')
        ->assertSet('note', 'Agreed with Ann')
        ->assertDispatched('rg-admin-toast', message: $said);

    // Set by somebody else while another is typed in: theirs is shown, not written over.
    $value->delete();
    $list = Livewire::test(StepValuesByHand::class)->call('add')->set('game', (string) $this->game->id)->set('step', 'started')->assertSet('changing', null);
    $theirs = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0700']);
    $list->set('value', '0.05')->call('save')->assertSet('changing', $theirs->id)->assertSet('value', '0.07')->assertDispatched('rg-admin-toast', message: $said)->assertNotDispatched('step-value-set');

    expect($theirs->refresh()->value)->toBe('0.0700');
});

it('says why a value of a round the game no longer has can’t be changed, and takes it off', function () {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'round_9', 'value' => '0.0200']);

    Livewire::test(StepValuesByHand::class)->call('change', $value->id)->set('value', '0.03')->call('save')
        ->assertHasErrors('step')
        ->assertSeeHtml('role="alert"')
        ->call('remove', $value->id);

    expect(TrafficStepValue::query()->count())->toBe(0);
});

it('ties each error to its field, and lets go of it once another game or step is chosen', function () {
    Livewire::test(StepValuesByHand::class)->call('add')->call('save')
        ->assertSee('Choose the game first.')
        ->assertSeeHtml('aria-invalid="true" aria-describedby="by-hand-game-error"')
        ->assertSeeHtml('id="by-hand-game-error"')
        ->set('game', (string) $this->game->id)
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasErrors('step')
        ->set('step', 'email')
        ->assertHasNoErrors();
});

it('takes a field sent as a list for an empty one, and saves nothing by it', function (string $field, string $empty, ?string $refused) {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200', 'mode' => TrafficStepValueMode::Thin, 'note' => 'Agreed with Ann']);

    // Of a step not set yet, everything else filled in.
    $new = Livewire::test(StepValuesByHand::class)->call('add')
        ->set('game', (string) $this->game->id)->set('step', 'email')->set('value', '0.05')->set('mode', 'always')->set('note', 'Ours')
        ->set($field, ['x'])
        ->assertSet($field, $empty)
        ->call('save');
    $refused === null ? $new->assertHasNoErrors() : $new->assertHasErrors($refused);

    expect(TrafficStepValue::query()->where('step', 'email')->count())->toBe($refused === null ? 1 : 0);

    // Of one that is set, what is kept stays as it was.
    if (in_array($field, ['value', 'mode'], true)) {
        Livewire::test(StepValuesByHand::class)->call('change', $value->id)->set($field, ['x'])->call('save');
        expect($value->refresh()->only(['value', 'note']))->toBe(['value' => '0.0200', 'note' => 'Agreed with Ann']);
    }
})->with([
    'the game' => ['game', '', 'game'],
    'the step' => ['step', '', 'step'],
    'the value' => ['value', '', 'value'],
    'when it counts' => ['mode', 'always', null],
    'the note' => ['note', '', null],
]);

it('keeps the address on the step being set', function () {
    Livewire::test(StepValuesByHand::class, ['open' => $this->game->id.'.started'])
        ->set('step', 'email')
        ->assertDispatched('step-by-hand-opened', open: $this->game->id.'.email')
        ->set('game', '')
        ->assertDispatched('step-by-hand-opened', open: '');
});

it('reads how many rounds a game has once, however many of its steps are offered', function () {
    $list = Livewire::test(StepValuesByHand::class)->call('add');
    DB::enableQueryLog();
    $list->set('game', (string) $this->game->id);

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'round_count'))->count())->toBe(1);
});

it('lays the steps of games never published out by their first content set in use, all of them read at once', function () {
    $draft = function (int $rounds): Game {
        $game = publishableGameDraft($rounds)['game'];
        GameContentSet::query()->where('game_id', $game->id)->update(['position' => 1]);
        // One put away, before it, and one after it.
        GameContentSet::factory()->create(['game_id' => $game->id, 'position' => 0, 'archived_at' => now()]);
        GameContentSet::factory()->create(['game_id' => $game->id, 'position' => 2]);
        TrafficStepValue::factory()->create(['game_id' => $game->id, 'step' => 'round_'.($rounds - 1)]);

        return $game;
    };
    $reads = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(StepValuesByHand::class);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $two = $draft(2);
    $ofOne = $reads();
    [$three, $four] = [$draft(3), $draft(4)];
    $empty = Game::factory()->create();

    expect($reads())->toBe($ofOne)
        ->and(app(GameWorthQuery::class)->roundsOf([$two->id, $three->id, $four->id, $empty->id, $this->game->id]))->toEqualCanonicalizing([$two->id => 2, $three->id => 3, $four->id => 4, $empty->id => 1, $this->game->id => app(GameWorthQuery::class)->rounds($this->game)]);
});

it('says so of a value taken off in another tab, and never makes it anew', function () {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200']);
    $list = Livewire::test(StepValuesByHand::class)->call('change', $value->id);
    $value->delete();

    $list->set('value', '0.05')->call('save')->assertDispatched('rg-admin-toast', message: 'This value was taken off since.', tone: 'error');
    Livewire::test(StepValuesByHand::class)->call('change', $value->id)->assertSet('editing', false);

    expect(TrafficStepValue::query()->count())->toBe(0);
});

it('never sets a value over one somebody else set at the same moment', function () {
    $list = Livewire::test(StepValuesByHand::class)->call('add')->set('game', (string) $this->game->id)->set('step', 'started')->set('value', '0.05');
    // Theirs is there by the time ours is written — once the administrator is locked — though not when it was looked for.
    User::retrieved(fn () => DB::table('traffic_step_values')->insertOrIgnore(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.02', 'mode' => 'always', 'set_by_user_id' => auth()->id(), 'created_at' => now(), 'updated_at' => now()]));

    $list->call('save')->assertNotDispatched('step-value-set')->assertSet('editing', true)->assertSet('changing', TrafficStepValue::query()->sole()->id);
    expect((float) TrafficStepValue::query()->sole()->value)->toBe(0.02);
});

it('is for administrators alone, to the last', function () {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200']);
    [$changing, $list] = [Livewire::test(StepValuesByHand::class)->call('change', $value->id)->set('value', '0.05'), Livewire::test(StepValuesByHand::class)];
    $this->actingAs(User::factory()->create());

    Livewire::test(StepValuesByHand::class)->assertForbidden();
    $changing->call('save')->assertForbidden();
    $list->call('remove', $value->id)->assertForbidden();
    expect((float) $value->refresh()->value)->toBe(0.02);
});
