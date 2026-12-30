<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\GameAudience;
use App\Enums\GameStatus;
use App\Enums\UserRole;
use App\Filament\Pages\ExperimentsPage;
use App\Filament\Pages\GrowthAnalyticsPage;
use App\Livewire\Admin\PeriodGoals;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\GameTrafficPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 * Growth → Experiments, a traffic period's versions compared by any goal of
 * Analytics → Funnels: chosen from the common list, counted after the page is
 * drawn, each version against the reference by the rule the page's own
 * figures follow; and why a goal can't be counted here.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->game = Game::factory()->status(GameStatus::Live)->create(['internal_name' => 'Taste']);
    $this->period = comparisonPeriod($this->game, [7 => 60, 8 => 40], '2026-11-02 09:00:00', '2026-11-20 09:00:00');
    $this->goal = keptFunnel('Post opened after a game', [FunnelStepType::Landed, FunnelStepType::PostOpened], ['is_goal' => true]);
    readMoments();
});

/** The card of a period, a goal chosen and its figures read as the browser asks for them. */
function comparedBy(GameTrafficPeriod $period, ?Funnel $goal): mixed
{
    $card = Livewire::test(PeriodGoals::class, ['periodId' => $period->id, 'goal' => (string) $goal?->id]);

    return $card->viewData('state') === 'reading' ? $card->call('count') : $card;
}

/** So many players of a version, the first of them on to a post. */
function playersOn(GameTrafficPeriod $period, int $version, int $players, int $reached, int $from): void
{
    for ($person = $from; $person < $from + $players; $person++) {
        playerInPeriod($period, $version, $person, '05 10:00');

        if ($person < $from + $reached) {
            moment($person, AnalyticsStep::PostOpened, '05 10:20');
        }
    }
}

it('counts nothing until a goal is chosen, then every version against the reference', function () {
    playersOn($this->period, 7, 30, 12, 1);
    playersOn($this->period, 8, 25, 22, 101);

    $card = comparedBy($this->period, null)->assertSee(['Compare by any goal', 'Choose a goal to see which version brings more of it.']);
    expect($card->viewData('state'))->toBe('none')
        // Those administrators made first, then the site's own.
        ->and(array_column($card->viewData('options'), 'label'))->toContain('None', 'Post opened after a game', 'Account confirmed', 'Game finished')
        ->and($card->viewData('options')[1])->toBe(['value' => (string) $this->goal->id, 'label' => 'Post opened after a game']);

    $card->set('goal', (string) $this->goal->id)->assertDispatched('compare-by-goal', goal: (string) $this->goal->id);
    expect($card->viewData('state'))->toBe('reading');

    $card->call('count')->assertSee(['From the start of the game: Opened a post, within 7 days.', 'Reference', 'Strong evidence', 'Figures read 12:00 UTC'])->assertDontSee('may still reach it');
    expect($card->viewData('rows'))->toBe([
        ['label' => 'V7', 'reference' => true, 'visitors' => '30', 'reached' => '12', 'rate' => '40.0%', 'change' => null, 'tone' => null, 'evidence' => null, 'note' => null],
        ['label' => 'V8', 'reference' => false, 'visitors' => '25', 'reached' => '22', 'rate' => '88.0%', 'change' => '+48.0 pp', 'tone' => 'good', 'evidence' => 'Strong evidence', 'note' => null],
    ])->and($card->viewData('href'))->toBe(GrowthAnalyticsPage::getUrl(['tab' => 'funnels', 'funnel' => $this->goal->id]));

    // Kept for whoever looks next, until Refresh.
    playersOn($this->period, 8, 1, 1, 200);
    expect(Livewire::test(PeriodGoals::class, ['periodId' => $this->period->id, 'goal' => (string) $this->goal->id])->viewData('rows')[1])->toMatchArray(['visitors' => '25', 'reached' => '22', 'rate' => '88.0%']);
    $this->travel(1)->minutes();
    expect($card->call('refreshFigures')->viewData('rows')[1])->toMatchArray(['visitors' => '26', 'reached' => '23', 'rate' => '88.5%'])
        ->and($card->set('goal', '')->viewData('state'))->toBe('none');
});

it('counts anew a goal changed while it was counted, and never shows the old figures as its own', function () {
    playersOn($this->period, 7, 3, 2, 1);
    moment(1, AnalyticsStep::PostVoted, '05 10:30');
    readMoments();
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed): void {
        // Somebody else saves it as the count of the first runs.
        if (! $changed && str_contains($query->sql, 'ROW_NUMBER()')) {
            $changed = true;
            $this->goal->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted])->toArray()])->save();
        }
    });

    $card = comparedBy($this->period, $this->goal);
    expect($changed)->toBeTrue()
        ->and($card->viewData('state'))->toBe('reading')
        ->and($card->viewData('rows'))->toBe([]);
    $card->assertSee('From the start of the game: Voted, within 7 days.');

    expect(array_column($card->call('count')->viewData('rows'), 'reached'))->toBe(['1', '0'])
        ->and($card->viewData('state'))->toBe('read');
});

it('draws what is kept of the goal it names, though that is changed as the page is drawn', function () {
    playersOn($this->period, 7, 3, 2, 1);
    moment(1, AnalyticsStep::PostVoted, '05 10:30');
    readMoments();
    // Both are kept: what it counts now, and what it is about to be changed to.
    comparedBy($this->period, $this->goal);
    $before = $this->goal->definition;
    $this->goal->forceFill(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted])->toArray()])->save();
    comparedBy($this->period, $this->goal);
    $this->goal->forceFill(['definition' => $before])->save();
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        // Somebody else saves it once the page has read it.
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '"funnels"') && str_contains($query->sql, 'limit 1') && ++$asked === 1) {
            Funnel::query()->whereKey($this->goal->id)->update(['definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted])->toArray()]);
        }
    });

    $card = Livewire::test(PeriodGoals::class, ['periodId' => $this->period->id, 'goal' => (string) $this->goal->id])->assertSee('From the start of the game: Opened a post, within 7 days.');

    expect($asked)->toBeGreaterThan(0)->and(array_column($card->viewData('rows'), 'reached'))->toBe(['2', '0']);
    $card->call('$refresh')->assertSee('From the start of the game: Voted, within 7 days.');
    expect(array_column($card->viewData('rows'), 'reached'))->toBe(['1', '0']);
});

it('says when it is too early, and that some may still reach it', function () {
    $running = comparisonPeriod($this->game, [7 => 60, 8 => 40], '2026-11-25 09:00:00');
    playerInPeriod($running, 7, 1, '26 10:00');
    playerInPeriod($running, 8, 2, '26 10:00');
    moment(2, AnalyticsStep::PostOpened, '26 10:20');

    $card = comparedBy($running, $this->goal)->assertSee('Whoever started in the last 7 days may still reach it.');
    expect($card->viewData('rows')[1])->toMatchArray(['rate' => '100.0%', 'change' => '+100.0 pp', 'tone' => null, 'evidence' => 'Too early', 'note' => 'Fewer than 10 reached it in one of the two']);

    // One version alone has nothing to be compared with, nor has anybody not sent.
    $single = comparisonPeriod($this->game, [7 => 100], '2026-11-01 09:00:00', '2026-11-02 09:00:00');
    expect(comparedBy($single, $this->goal)->viewData('rows'))->toBe([
        ['label' => 'V7', 'reference' => false, 'visitors' => '0', 'reached' => '0', 'rate' => '—', 'change' => null, 'tone' => null, 'evidence' => null, 'note' => null],
    ]);
});

it('says why a goal can’t be counted here, and who alone can reach one', function () {
    $signedUp = Funnel::query()->where('built_in', 'signed_up')->sole();
    $players = comparisonPeriod($this->game, [7 => 60, 8 => 40], '2026-11-03 09:00:00', '2026-11-20 09:00:00', GameAudience::Authenticated);
    $card = comparedBy($players, $signedUp)->assertSee('“Signed up” can’t be counted here. It has a sign-up in it, and logged-in players have an account already.');
    expect($card->viewData('state'))->toBe('none');

    comparedBy($this->period, keptFunnel('Starts it', [FunnelStepType::Landed, FunnelStepType::GameStarted], ['is_goal' => true]))->assertSee('It ends where the game starts, so everyone who plays reaches it.');
    comparedBy($this->period, Funnel::query()->where('built_in', 'new_account')->sole())->assertSee('Of the visitors, only these can reach it: New visitors only.');
});

it('counts nothing that is deleted by now, nor a period longer than is read at a time, and tells what was recorded late', function () {
    $says = fn (string $from, string $to, ?Funnel $goal): ?string => comparedBy(comparisonPeriod($this->game, [7 => 60, 8 => 40], $from, $to), $goal)->viewData('why');
    $finished = Funnel::query()->where('built_in', 'completed')->sole();

    // What is done with posts is kept for less long than the rest: some of it would be missing, and not of the versions alike.
    expect($says('2026-08-20 09:00:00', '2026-09-10 09:00:00', $this->goal))->toBe('“Opened a post” is kept for 90 days, and this period began before that.')
        ->and($says('2026-08-20 09:00:00', '2026-09-10 09:00:00', $finished))->toBeNull()
        ->and($says('2025-10-20 09:00:00', '2025-11-10 09:00:00', $finished))->toBe('The plays of a game are kept for 400 days, and this period began before that.')
        ->and($says('2026-06-01 09:00:00', '2026-09-10 09:00:00', $finished))->toBe('This period ran for 102 days, and a goal is counted over 93 at most.')
        ->and($says('2026-09-02 09:00:00', '2026-11-29 09:00:00', $this->goal))->toBeNull();

    playersOn($this->period, 7, 1, 1, 1);
    comparedBy($this->period, $this->goal)->assertSee('“Opened a post” was first recorded on 5 Nov 2026: of those who came sooner some may have done it unrecorded.')
        ->set('goal', (string) $finished->id)->assertSee('“Finished a game” was never recorded yet, so nobody can have reached it.');
});

it('keeps a goal archived later, forgets one that isn’t there, and tells what couldn’t be counted', function () {
    $this->goal->forceFill(['archived_at' => now()])->save();
    expect(array_column(comparedBy($this->period, $this->goal)->viewData('options'), 'label'))->toContain('Post opened after a game · archived')
        ->and(array_column(comparedBy($this->period, null)->viewData('options'), 'label'))->not->toContain('Post opened after a game · archived')
        ->and(comparedBy($this->period, null)->set('goal', '999999')->get('goal'))->toBe('')
        ->and(comparedBy($this->period, null)->set('goal', 'x')->get('goal'))->toBe('')
        // A funnel that is no goal is not among them.
        ->and(comparedBy($this->period, null)->set('goal', (string) keptFunnel('No goal')->id)->get('goal'))->toBe('');

    $fails = true;
    Exceptions::fake();
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        throw_if($fails && str_contains($query->sql, 'analytics_moments'), new RuntimeException('Too long.'));
    });
    $card = comparedBy($this->period, Funnel::query()->where('built_in', 'voted')->sole())->assertSee(['It couldn’t be counted.', 'Count again']);
    $fails = false;
    expect($card->call('refreshFigures')->assertDontSee('It couldn’t be counted.')->viewData('state'))->toBe('read');

    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    comparedBy($this->period, Funnel::query()->where('built_in', 'rated')->sole())->assertSee('no goal can be counted for now');
});

it('stands on the period’s page, its goal in the address, while Funnels are on and Analytics may be opened', function () {
    $url = ['period' => (string) $this->period->id, 'goal' => (string) $this->goal->id];
    $page = Livewire::withQueryParams($url)->test(ExperimentsPage::class)->call('load')
        ->assertSeeLivewire(PeriodGoals::class)->assertSee('Post opened after a game')->assertSet('goal', (string) $this->goal->id);
    $page->dispatch('compare-by-goal', goal: '')->assertSet('goal', '');

    // Nothing of it on the list, nor of a goal that is no number.
    Livewire::withQueryParams(['goal' => $url['goal']])->test(ExperimentsPage::class)->call('load')->assertSet('goal', '')->assertDontSeeLivewire(PeriodGoals::class);
    Livewire::withQueryParams([...$url, 'goal' => 'x'])->test(ExperimentsPage::class)->call('load')->assertSet('goal', '');

    config(['analytics.funnels.enabled' => false]);
    Livewire::withQueryParams($url)->test(ExperimentsPage::class)->call('load')->assertDontSeeLivewire(PeriodGoals::class);
});

it('answers only who may manage games and open Analytics, every request asking again', function () {
    $card = comparedBy($this->period, $this->goal);
    $this->admin->forceFill(['role' => UserRole::Moderator])->save();
    $card->call('count')->assertForbidden();
});
