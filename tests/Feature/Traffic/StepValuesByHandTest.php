<?php

use App\Enums\TrafficStepValueMode;
use App\Filament\Pages\TrafficSourcesPage;
use App\Livewire\Admin\StepValuesByHand;
use App\Models\ProjectSettings;
use App\Models\TrafficStepValue;
use App\Models\User;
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
        Livewire::test(StepValuesByHand::class, ['open' => $open])->assertSet('editing', false);
    }

    Livewire::withQueryParams(['tab' => 'value', 'hand' => $this->game->id.'.started'])
        ->test(TrafficSourcesPage::class)
        ->assertSet('hand', $this->game->id.'.started')
        ->dispatch('step-by-hand-closed')
        ->assertSet('hand', '');

    Livewire::withQueryParams(['tab' => 'value', 'hand' => '<b>'])->test(TrafficSourcesPage::class)->assertSet('hand', '');
});

it('says so of a value taken off in another tab, and never makes it anew', function () {
    $value = TrafficStepValue::factory()->create(['game_id' => $this->game->id, 'step' => 'started', 'value' => '0.0200']);
    $list = Livewire::test(StepValuesByHand::class)->call('change', $value->id);
    $value->delete();

    $list->set('value', '0.05')->call('save')->assertDispatched('rg-admin-toast', message: 'This value was taken off since.', tone: 'error');
    Livewire::test(StepValuesByHand::class)->call('change', $value->id)->assertSet('editing', false);

    expect(TrafficStepValue::query()->count())->toBe(0);
});

it('is for administrators alone', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(StepValuesByHand::class)->assertForbidden();
});
