<?php

use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Traffic\MarkTrafficVisitAction;
use App\Actions\Traffic\RecordGoalsReachedAction;
use App\Actions\Traffic\RevalueOpenVisitsAction;
use App\Actions\Traffic\SaveTrafficPricesAction;
use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficEvent;
use App\Enums\TrafficKnownReason;
use App\Enums\TrafficStepValueMode;
use App\Enums\UserRole;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\TrafficSourcesPage;
use App\Filament\Resources\Games\Pages\EditGameFlow;
use App\Filament\Resources\Games\Pages\GameValue;
use App\Livewire\Admin\StepWorthComparison;
use App\Models\AnalyticsDirtyDay;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\GameFlow;
use App\Models\TrafficChanceRun;
use App\Models\TrafficConversion;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Models\TrafficSource;
use App\Models\TrafficStepValue;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitGoal;
use App\Models\User;
use App\Queries\Traffic\GameWorthQuery;
use App\Services\Traffic\TrafficVisitWorth;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The worth counted by goals in force (docs/architecture/traffic.md, "Worth
 * by goals"): switched on and off in the prices, so that every visit goes on
 * counting as when it came; the goals each visit brought recorded as the
 * steps are; and what a visit, a step and a postback are worth by them.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->game = Game::factory()->create(['title' => 'Trust your eyes']);
    readMoments();
    $this->voters = votersGoal();
    priceGoals([$this->voters->id => '0.10']);
    goalChances([
        builtIn(BuiltInGoal::Account)->id => ['opened' => 0.25, 'started' => 0.5],
        builtIn(BuiltInGoal::Published)->id => ['opened' => 0.1, 'started' => 0.2, 'account' => 0.4],
        builtIn(BuiltInGoal::ReturnedWeek)->id => ['opened' => 0, 'account' => 0.5],
        $this->voters->id => ['opened' => 0.2, 'account' => 0.3],
    ]);
});

/**
 * A finished run in which each goal has the chances told, by step, for the
 * whole site.
 *
 * @param  array<int, array<string, float|int>>  $chances
 */
function goalChances(array $chances, bool $thin = false): TrafficChanceRun
{
    $run = TrafficChanceRun::query()->create([
        'status' => 'finished', 'reason' => 'nightly', 'price_set_id' => TrafficPriceSet::current()->id, 'matured_before' => now(), 'visits_scanned' => 40, 'started_at' => now(), 'finished_at' => now(),
        'goals' => Funnel::query()->whereIn('id', array_keys($chances))->pluck('lock_version', 'id')->all(), 'goals_counted_at' => now(),
    ]);

    foreach ($chances as $goalId => $steps) {
        foreach ($steps as $step => $chance) {
            TrafficGoalChance::query()->create(['run_id' => $run->id, 'goal_id' => $goalId, 'slice_key' => '*', 'step' => $step, 'visitors' => 100, 'reached' => (int) ($chance * 100), 'chance' => $chance, 'thin' => $thin]);
        }
    }

    return $run;
}

function countByGoals(): TrafficPriceSet
{
    return app(SaveTrafficPricesAction::class)->countBy(auth()->user(), true, TrafficPriceSet::current()->id);
}

/** What a visit is worth now: so far, and still to come. */
function worthNow(TrafficVisit $visit): array
{
    $values = app(TrafficVisitWorth::class)->values($visit->refresh(), CarbonImmutable::now());

    return [(float) $values['real'], (float) $values['expected']];
}

function recordGoals(): int
{
    app()->forgetScopedInstances();

    return app(RecordGoalsReachedAction::class)->handle(microtime(true) + 10);
}

it('is off until an administrator switches it on, for the visits that come from then on', function () {
    $before = paidVisit('ann', '20 11:00');
    $set = countByGoals();
    $after = paidVisit('bob', '20 11:30');

    expect($set->by_goals)->toBeTrue()
        ->and($set->summary)->toBe('The worth counts by goals from here on')
        ->and($set->goalPrices())->toBe([$this->voters->id => '0.1000'])
        // By accounts: no chance of one was worked out. By goals: 25% × $0.50 + 10% × $1 + 20% × $0.10.
        ->and(worthNow($before))->toBe([0.0, 0.0])
        ->and(worthNow($after))->toBe([0.0, 0.245]);
});

it('carries how the worth is counted over every other save, and changes it back the same way', function () {
    $set = countByGoals();
    $prices = app(SaveTrafficPricesAction::class)->prices($this->admin, $set->only(['account_price', 'post_bonus', 'returned_bonus', 'login_price']), $set->id);
    $groups = app(SaveTrafficPricesAction::class)->groups($this->admin, [['key' => 'all', 'name' => 'All', 'percent' => 100, 'countries' => []]], $prices->id);
    expect($prices->by_goals)->toBeTrue()->and($groups->by_goals)->toBeTrue();

    $back = app(SaveTrafficPricesAction::class)->countBy($this->admin, false, $groups->id);
    expect($back->by_goals)->toBeFalse()
        ->and($back->summary)->toBe('The worth counts by accounts again')
        ->and($back->only(['goal_prices', 'country_groups', 'account_price']))->toBe($groups->only(['goal_prices', 'country_groups', 'account_price']));
});

it('doesn’t count by goals before each of them has a chance, nor while funnels are switched off', function () {
    $sets = TrafficPriceSet::query()->count();
    $refused = fn (string $says) => expect(fn () => countByGoals())->toThrow(CannotManageTrafficException::class, $says)->and(TrafficPriceSet::query()->count())->toBe($sets);

    // Changed since it was counted.
    $this->voters->forceFill(['lock_version' => 2])->save();
    $refused('The chances of “Voted within a week” aren’t counted yet');

    TrafficChanceRun::query()->delete();
    $refused('The chances of “Account confirmed”, “Published a post”, “Came back within a week”, “Voted within a week” aren’t counted yet');

    config(['analytics.funnels.enabled' => false]);
    $refused('Funnels are switched off');
});

it('says before the switch which goals there is nothing to count from yet', function () {
    TrafficGoalChance::query()->where('goal_id', $this->voters->id)->delete();

    Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load')
        ->assertDontSee('Not possible yet')
        ->call('askCounting')
        ->assertSee('There is nothing to count “Voted within a week” from yet: worth $0 until there is.');
    expect(countByGoals()->by_goals)->toBeTrue();
});

it('refuses a switch over prices saved since, or to what counts already', function () {
    $drawn = TrafficPriceSet::current()->id;
    countByGoals();

    expect(fn () => app(SaveTrafficPricesAction::class)->countBy($this->admin, true, $drawn))->toThrow(CannotManageTrafficException::class)
        ->and(fn () => countByGoals())->toThrow(CannotManageTrafficException::class, 'Someone saved how the worth is counted')
        ->and(fn () => app(SaveTrafficPricesAction::class)->countBy(User::factory()->create(), false, TrafficPriceSet::current()->id))->toThrow(CannotManageTrafficException::class);
});

it('is worth the goals a visit brought, and expects the others', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00', visit: ['worth_percent' => 60]);
    expect(worthNow($visit))->toBe([0.0, 0.147]);

    TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $this->voters->id, 'reached_at' => now(), 'counted_to' => now()]);
    expect(worthNow($visit))->toBe([0.06, 0.135]);

    // Half of those who start confirm: the best of the steps it reached.
    $visit->forceFill(['started_at' => now()])->save();
    expect(worthNow($visit))->toBe([0.06, 0.27]);

    // An account, its post and its return by the visit's own marks; what an account leads on to by its own chances.
    $visit->forceFill(['signup_at' => now(), 'account_at' => now()])->save();
    expect(worthNow($visit))->toBe([0.36, 0.3]);
    $visit->forceFill(['post_published_at' => now()])->save();
    expect(worthNow($visit))->toBe([0.96, 0.06]);
});

it('expects a goal for as long as the visit can bring it', function () {
    countByGoals();
    $open = paidVisit('ann', '20 11:00');
    $account = paidVisit('bob', '20 11:00', marks: ['signup_at', 'account_at']);
    expect(worthNow($account))->toBe([0.5, 0.53]);

    // Eight days on: the week of a return is over, and the click's own week with a day to vote from isn't.
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00:00'));
    expect(worthNow($account))->toBe([0.5, 0.43])->and(worthNow($open))->toBe([0.0, 0.245]);

    $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00:00'));
    expect(worthNow($account))->toBe([0.5, 0.4])->and(worthNow($open))->toBe([0.0, 0.0]);
});

it('expects no goal its time is over for, with an account or without', function () {
    $prompt = keptFunnel('Voted within a day', [FunnelStepType::Landed, FunnelStepType::Voted], ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Day)->toArray()]);
    priceGoals([$prompt->id => '1']);
    goalChances([builtIn(BuiltInGoal::Account)->id => ['opened' => 0.25], builtIn(BuiltInGoal::Published)->id => ['opened' => 0], builtIn(BuiltInGoal::ReturnedWeek)->id => ['opened' => 0], $prompt->id => ['opened' => 0.5]]);
    countByGoals();
    $visit = paidVisit('ann', '20 11:00');
    expect(worthNow($visit))->toBe([0.0, 0.625]);

    // The click holds the visitor for a day; a vote within a day of that is the last there can be.
    $this->travelTo(CarbonImmutable::parse('2026-11-22 11:00:00'));
    expect(worthNow($visit))->toBe([0.0, 0.125]);
});

it('is worth a sign-in or nothing where the visitor is known', function () {
    $set = TrafficPriceSet::current();
    app(SaveTrafficPricesAction::class)->prices($this->admin, [...$set->only(['account_price', 'post_bonus', 'returned_bonus']), 'login_price' => '0.02'], $set->id);
    countByGoals();
    $known = paidVisit('ann', '20 11:00', visit: ['known' => true]);
    $signedIn = paidVisit('bob', '20 11:00', visit: ['known' => true, 'known_reason' => TrafficKnownReason::Login, 'login_at' => now()]);
    TrafficVisitGoal::query()->create(['visit_id' => $signedIn->id, 'goal_id' => $this->voters->id, 'reached_at' => now(), 'counted_to' => now()]);

    expect(worthNow($known))->toBe([0.0, 0.0])->and(worthNow($signedIn))->toBe([0.02, 0.0]);
});

it('takes a step set by hand for all it is worth', function () {
    countByGoals();
    TrafficStepValue::query()->create(['game_id' => $this->game->id, 'step' => 'opened', 'value' => '1.5', 'mode' => TrafficStepValueMode::Always, 'set_by_user_id' => $this->admin->id]);
    $visit = paidVisit('ann', '20 11:00');
    expect(worthNow($visit))->toBe([0.0, 1.5]);

    // What it brought is a part of that.
    TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $this->voters->id, 'reached_at' => now(), 'counted_to' => now()]);
    expect(worthNow($visit))->toBe([0.1, 1.4]);

    // Only while the chance of an account leans on the slice above: until enough visits of this one brought it.
    TrafficStepValue::query()->update(['mode' => TrafficStepValueMode::Thin]);
    expect(worthNow($visit)[1])->toBe(1.4);
    TrafficGoalChance::query()->create(['run_id' => TrafficChanceRun::query()->max('id'), 'goal_id' => builtIn(BuiltInGoal::Account)->id, 'slice_key' => app(TrafficVisitWorth::class)->sliceOf($visit)->key(), 'step' => 'opened', 'visitors' => 100, 'reached' => 40, 'chance' => 0.4, 'thin' => false]);
    expect(worthNow($visit)[1])->toBe(0.3);
});

it('counts by accounts again while funnels are switched off', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00', marks: ['signup_at', 'account_at']);
    TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $this->voters->id, 'reached_at' => now(), 'counted_to' => now()]);
    config(['analytics.funnels.enabled' => false]);

    expect(worthNow($visit))->toBe([0.5, 0.0]);
});

it('records the goals visits brought once, of those that count by them', function () {
    $before = paidVisit('zoe', '20 10:00', [AnalyticsStep::PostVoted]);
    countByGoals();
    $ann = paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    $bob = paidVisit('bob', '20 11:00');

    expect(recordGoals())->toBe(1);
    $recorded = TrafficVisitGoal::query()->sole();
    expect([$recorded->visit_id, $recorded->goal_id, $recorded->reached_at->toDateTimeString()])->toBe([$ann->id, $this->voters->id, '2026-11-20 11:01:00'])
        ->and([(float) $ann->refresh()->value_real, (float) $ann->value_expected])->toBe([0.1, 0.225]);

    // Nothing new; then a second vote of one, and the first of the other.
    expect(recordGoals())->toBe(0);
    moment(browserKey('ann'), AnalyticsStep::PostVoted, CarbonImmutable::now(), ['visit_id' => $ann->id, 'session_id' => $ann->id, 'subject' => 8]);
    moment(browserKey('bob'), AnalyticsStep::PostVoted, CarbonImmutable::now(), ['visit_id' => $bob->id, 'session_id' => $bob->id, 'subject' => 8]);
    expect(recordGoals())->toBe(1)->and(TrafficVisitGoal::query()->pluck('visit_id')->all())->toBe([$ann->id, $bob->id]);
});

it('records a goal of the last visit it was reached from, on the day it came', function () {
    countByGoals();
    $first = paidVisit('ann', '16 10:00');
    $second = paidVisit('ann', '18 10:00');
    $third = paidVisit('ann', '20 10:00', [AnalyticsStep::PostVoted], visit: ['known' => true]);
    AnalyticsDirtyDay::query()->delete();

    expect(recordGoals())->toBe(1)->and(TrafficVisitGoal::query()->sole()->visit_id)->toBe($second->id)
        ->and(AnalyticsDirtyDay::query()->pluck('day')->map(fn (mixed $day): string => substr((string) $day, 0, 10))->all())->toBe(['2026-11-18']);
});

it('looks from the day before the switch, where a network’s own day is behind', function () {
    countByGoals();
    paidVisit('ann', '20 11:00');
    $clicked = paidVisit('bob', '20 11:30', [AnalyticsStep::PostVoted], visit: ['network_day' => '2026-11-19']);
    AnalyticsMoment::query()->update(['day' => '2026-11-19']);

    expect(recordGoals())->toBe(1)->and(TrafficVisitGoal::query()->sole()->visit_id)->toBe($clicked->id);
});

it('keeps its place from the first pass on, though nobody did anything yet', function () {
    countByGoals();
    recordGoals();

    expect(AnalyticsRollupState::current()->goals_recorded_to)->toBe(0);
});

it('records the other goals while one fails, and goes on without it after half an hour', function () {
    $commented = keptFunnel('Commented within a week', [FunnelStepType::Landed, FunnelStepType::Commented], ['is_goal' => true]);
    priceGoals([$this->voters->id => '0.10', $commented->id => '0.30']);
    goalChances(array_fill_keys(Funnel::query()->where('is_goal', true)->pluck('id')->all(), ['opened' => 0.1]));
    countByGoals();
    $visit = paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted, AnalyticsStep::Commented]);
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        throw_if($fails && str_contains($query->sql, 'reached_at') && in_array('post_voted', $query->bindings, true), new RuntimeException('Too long.'));
    });

    expect(recordGoals())->toBe(1)->and(TrafficVisitGoal::query()->pluck('goal_id')->all())->toBe([$commented->id])
        ->and(AnalyticsRollupState::current()->only(['goals_recorded_to', 'goals_record_tries']))->toBe(['goals_recorded_to' => AnalyticsMoment::query()->min('id') - 1, 'goals_record_tries' => 1]);

    // It passed: the vote is recorded then.
    $fails = false;
    expect(recordGoals())->toBe(1)->and(TrafficVisitGoal::query()->where('visit_id', $visit->id)->count())->toBe(2)
        ->and(AnalyticsRollupState::current()->goals_record_tries)->toBe(0);

    // It doesn't: the last pass goes on without.
    $fails = true;
    paidVisit('bob', '20 11:00', [AnalyticsStep::PostVoted]);
    AnalyticsRollupState::current()->forceFill(['goals_record_tries' => RecordGoalsReachedAction::TRIES - 1])->save();
    recordGoals();
    expect(AnalyticsRollupState::current()->only(['goals_recorded_to', 'goals_record_tries']))->toBe(['goals_recorded_to' => AnalyticsMoment::query()->max('id'), 'goals_record_tries' => 0]);
});

it('never counts again what a goal recorded counted, though what came before it is no longer kept', function () {
    $thrice = keptFunnel('Three votes', [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::Voted, ['times' => 3])], ['is_goal' => true]);
    priceGoals([$thrice->id => '0.10']);
    goalChances(array_fill_keys(Funnel::query()->where('is_goal', true)->pluck('id')->all(), ['opened' => 0.1]));
    countByGoals();
    // A visit a day, each voting on another post.
    foreach (range(12, 19) as $day) {
        $visit = paidVisit('ann', $day.' 10:00');
        moment(browserKey('ann'), AnalyticsStep::PostVoted, $day.' 10:01', ['visit_id' => $visit->id, 'session_id' => $visit->id, 'subject' => $day]);
    }

    recordGoals();
    $recorded = TrafficVisitGoal::query()->orderBy('visit_id')->pluck('visit_id')->all();

    AnalyticsMoment::query()->where('day', '2026-11-12')->where('step', AnalyticsStep::PostVoted)->delete();
    AnalyticsRollupState::current()->forceFill(['goals_recorded_to' => 0])->save();
    expect($recorded)->toHaveCount(2)->and(recordGoals())->toBe(0)
        ->and(TrafficVisitGoal::query()->orderBy('visit_id')->pluck('visit_id')->all())->toBe($recorded);
});

it('keeps how far a visit that reached a goal more than once counted for it', function () {
    $thrice = keptFunnel('Three votes on a post', [FunnelStepType::PostOpened, FunnelStep::of(FunnelStepType::Voted, ['times' => 3])], ['is_goal' => true]);
    priceGoals([$thrice->id => '0.10']);
    goalChances(array_fill_keys(Funnel::query()->where('is_goal', true)->pluck('id')->all(), ['opened' => 0.1]));
    countByGoals();
    $visit = paidVisit('ann', '20 10:00');
    $votes = function (int $from) use ($visit): void {
        foreach (range($from, $from + 3) as $minute) {
            moment(browserKey('ann'), $minute === $from ? AnalyticsStep::PostOpened : AnalyticsStep::PostVoted, '20 10:'.$minute, ['visit_id' => $visit->id, 'session_id' => $visit->id, 'subject' => $minute]);
        }
    };
    $kept = fn (): array => TrafficVisitGoal::query()->get()->map(fn (TrafficVisitGoal $goal): string => $goal->reached_at->format('H:i').' '.$goal->counted_to->format('H:i'))->all();

    $votes(11);
    $votes(21);
    expect(recordGoals())->toBe(1)->and($kept())->toBe(['10:14 10:24']);

    $votes(31);
    expect(recordGoals())->toBe(0)->and($kept())->toBe(['10:14 10:34']);
});

it('loses no goal of a person whose other visit counted later, where writing one fails', function () {
    $twice = keptFunnel('Two votes on a post', [FunnelStepType::PostOpened, FunnelStep::of(FunnelStepType::Voted, ['times' => 2])], ['is_goal' => true]);
    priceGoals([$twice->id => '0.10']);
    goalChances(array_fill_keys(Funnel::query()->where('is_goal', true)->pluck('id')->all(), ['opened' => 0.1]));
    countByGoals();
    [$tab, $other] = [paidVisit('ann', '20 10:00'), paidVisit('ann', '20 10:05')];
    $votes = function (TrafficVisit $visit, int $from): void {
        foreach (range($from, $from + 2) as $minute) {
            moment(browserKey('ann'), $minute === $from ? AnalyticsStep::PostOpened : AnalyticsStep::PostVoted, '20 10:'.$minute, ['visit_id' => $visit->id, 'session_id' => $visit->id, 'subject' => $minute]);
        }
    };
    $votes($tab, 11);
    expect(recordGoals())->toBe(1);

    // In the other tab, then in the first again, and the other's can't be written at once.
    $votes($other, 21);
    $votes($tab, 31);
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails, $other): void {
        throw_if($fails && str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'traffic_visit_goals') && in_array($other->id, $query->bindings, true), new RuntimeException('The connection is gone.'));
    });
    recordGoals();
    expect(TrafficVisitGoal::query()->pluck('visit_id')->all())->toBe([$tab->id]);

    $fails = false;
    expect(recordGoals())->toBe(1)
        ->and(TrafficVisitGoal::query()->orderBy('visit_id')->get()->map(fn (TrafficVisitGoal $goal): string => $goal->visit_id.' '.$goal->counted_to->format('H:i'))->all())->toBe([$tab->id.' 10:33', $other->id.' 10:23']);
});

it('records nothing, and keeps no place, while no visit counts by goals', function () {
    paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    expect(recordGoals())->toBe(0)->and(AnalyticsRollupState::current()->goals_recorded_to)->toBeNull();

    countByGoals();
    recordGoals();
    expect(AnalyticsRollupState::current()->goals_recorded_to)->not->toBeNull();

    // Switched back months ago: no visit of a day a goal is counted from is left.
    app(SaveTrafficPricesAction::class)->countBy($this->admin, false, TrafficPriceSet::current()->id);
    paidVisit('bob', '20 11:30');
    recordGoals();
    expect(AnalyticsRollupState::current()->goals_recorded_to)->not->toBeNull();
    $this->travelTo(CarbonImmutable::parse('2027-03-25 12:00:00'));
    readMoments();
    recordGoals();
    expect(AnalyticsRollupState::current()->goals_recorded_to)->toBeNull();
});

it('goes on from where it was cut short', function () {
    countByGoals();
    paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    recordGoals();
    $at = AnalyticsRollupState::current()->goals_recorded_to;
    AnalyticsRollupState::current()->forceFill(['moments_refreshed_at' => now()->subDay()])->save();
    $bob = paidVisit('bob', '20 11:00', [AnalyticsStep::PostVoted]);

    // Not while the steps aren't up to date.
    expect(recordGoals())->toBe(0)->and(AnalyticsRollupState::current()->goals_recorded_to)->toBe($at);
    readMoments();
    expect(recordGoals())->toBe(1)->and(TrafficVisitGoal::query()->orderByDesc('id')->first()->visit_id)->toBe($bob->id);
});

it('keeps what a visit brought once the goal has no price any more and is deleted', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    recordGoals();
    priceGoals([]);
    app(DeleteFunnelAction::class)->handle($this->admin, $this->voters->id);

    // By its own set, which gives the goal a price: only that nobody else can be expected to.
    expect(worthNow($visit))->toBe([0.1, 0.225])
        // One that comes now doesn't count it.
        ->and(worthNow(paidVisit('bob', '20 11:30')))->toBe([0.0, 0.225]);
});

it('records as the steps are written, every minute', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00');
    $visit->forceFill(['game_id' => $this->game->id])->save();
    AnalyticsRollupState::query()->delete();
    $this->artisan('analytics:refresh-visits')->assertSuccessful();
    app()->forgetScopedInstances();
    $this->artisan('analytics:refresh-visits')->assertSuccessful();

    expect(AnalyticsRollupState::current()->goals_recorded_to)->not->toBeNull();
});

it('records what the steps written the same minute reached', function () {
    $asked = keptFunnel('Opened the sign-in window', [FunnelStepType::Landed, FunnelStepType::AuthOpened], ['is_goal' => true]);
    priceGoals([$asked->id => '0.30']);
    goalChances(array_fill_keys([$asked->id, builtIn(BuiltInGoal::Account)->id, builtIn(BuiltInGoal::Published)->id, builtIn(BuiltInGoal::ReturnedWeek)->id], ['opened' => 0.1]));
    countByGoals();

    // One minute and the next: each visit's own mark is all there is of the step before the command runs.
    foreach (['ann' => '20 11:00', 'bob' => '20 11:30'] as $browser => $at) {
        $visit = paidVisit($browser, $at, marks: ['opened_at', 'auth_opened_at']);
        app()->forgetScopedInstances();
        $this->artisan('analytics:refresh-visits')->assertSuccessful();

        expect(TrafficVisitGoal::query()->where('visit_id', $visit->id)->pluck('goal_id')->all())->toBe([$asked->id])
            ->and((float) $visit->refresh()->value_real)->toBe(0.3);
    }
});

it('tells a network what a step is worth by the prices the click came under', function () {
    $before = paidVisit('ann', '20 11:00');
    countByGoals();
    $after = paidVisit('bob', '20 11:00');

    foreach ([$before, $after] as $visit) {
        app(MarkTrafficVisitAction::class)->handle($visit->id, TrafficEvent::Started, CarbonImmutable::now());
    }

    // 50% × $0.50 + 20% × $1.
    expect(TrafficConversion::query()->orderBy('visit_id')->get()->map(fn (TrafficConversion $told): float => (float) $told->value)->all())->toBe([0.0, 0.45])
        ->and((float) $after->refresh()->value_expected)->toBe(0.45);
});

it('settles a visit at its best step, what it brought already in full', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00');
    $worth = fn (): array => app(TrafficVisitWorth::class)->settled($visit->refresh());
    expect([(float) (string) $worth()['value'], $worth()['step']])->toBe([0.245, 'opened']);

    TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $this->voters->id, 'reached_at' => now(), 'counted_to' => now()]);
    expect([(float) (string) $worth()['value'], $worth()['step']])->toBe([0.325, 'opened']);

    // An account: $0.50 + 40% × $1 + 50% × $0.20 + the vote.
    $visit->forceFill(['account_at' => now(), 'signup_at' => now()])->save();
    expect([(float) (string) $worth()['value'], $worth()['step']])->toBe([1.1, 'account']);
});

it('settles an account at its first post and its return in full once they came', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00');
    $visit->forceFill(['account_at' => now(), 'signup_at' => now(), 'post_published_at' => now()])->save();
    $worth = fn (): float => (float) (string) app(TrafficVisitWorth::class)->settled($visit->refresh())['value'];

    // $0.50 + $1, and still to come: 50% × $0.20 + 30% × $0.10.
    expect($worth())->toBe(1.63);

    $visit->forceFill(['returned_at' => now()])->save();
    expect($worth())->toBe(1.73);
});

it('never settles a visit at less than it brought', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00');
    TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $this->voters->id, 'reached_at' => now(), 'counted_to' => now()]);
    TrafficStepValue::query()->create(['game_id' => $this->game->id, 'step' => 'opened', 'value' => '0.05', 'mode' => TrafficStepValueMode::Always, 'set_by_user_id' => $this->admin->id]);

    expect((float) (string) app(TrafficVisitWorth::class)->settled($visit)['value'])->toBe(0.1);
});

it('settles at what it brought though no step is worth anything any more, the goal deleted', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted]);
    recordGoals();
    priceGoals([]);
    app(DeleteFunnelAction::class)->handle($this->admin, $this->voters->id);
    TrafficGoalChance::query()->delete();
    app()->forgetScopedInstances();

    expect((float) (string) app(TrafficVisitWorth::class)->settled($visit->refresh())['value'])->toBe(0.1);
});

it('keeps a goal’s chances of the night before where it can’t be counted', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00'));
    readMoments();
    fortyClicks();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    countByGoals();
    $visit = cameAndDid('ann', '30 10:00', [AnalyticsStep::Arrived], visit: ['game_id' => $this->game->id, 'arrived_at' => '2026-12-31 11:00:00', 'network_day' => '2026-12-31', 'opened_at' => '2026-12-31 11:00:00']);
    DB::listen(function (QueryExecuted $query): void {
        throw_if(str_contains($query->sql, 'brought_by') && in_array('confirmed', $query->bindings, true), new RuntimeException('Too long.'));
    });
    app()->forgetScopedInstances();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $run = TrafficChanceRun::query()->latest('id')->first();
    $account = builtIn(BuiltInGoal::Account);

    expect($run->timesFailed($account))->toBe(1)->and($run->hasCounted($account))->toBeFalse()->and($run->goals_counted_at)->not->toBeNull()
        ->and((float) $visit->refresh()->value_expected)->toEqualWithDelta(0.245, 0.0001);
    $inGroups = fn (): int => TrafficGoalChance::query()->where('run_id', TrafficChanceRun::query()->max('id'))->where('goal_id', $account->id)->where('slice_key', 'like', '%k:%')->count();
    expect($inGroups())->toBeGreaterThan(0);

    // The groups hold other countries since: what theirs was isn't these.
    $set = TrafficPriceSet::current();
    app(SaveTrafficPricesAction::class)->groups($this->admin, array_map(fn (array $group): array => $group['key'] === $set->country_groups[0]['key'] ? [...$group, 'countries' => ['PT']] : $group, $set->country_groups), $set->id);
    app()->forgetScopedInstances();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    expect($inGroups())->toBe(0)->and(TrafficGoalChance::query()->where('run_id', TrafficChanceRun::query()->max('id'))->where('goal_id', $account->id)->where('slice_key', '*')->exists())->toBeTrue();
});

it('goes on counting a goal that lost its price for the visits that came while it had one', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00'));
    readMoments();
    fortyClicks();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    countByGoals();
    $came = fn (string $who): TrafficVisit => cameAndDid($who, '30 10:00', [AnalyticsStep::Arrived], visit: ['game_id' => $this->game->id, 'arrived_at' => '2026-12-31 11:00:00', 'network_day' => '2026-12-31', 'opened_at' => '2026-12-31 11:00:00']);
    $before = $came('ann');
    priceGoals([]);
    $after = $came('bob');

    app()->forgetScopedInstances();
    $this->artisan('traffic:work-out-worth', ['--when-changed' => true])->assertSuccessful();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();

    expect((float) $before->refresh()->value_expected)->toEqualWithDelta(0.245, 0.0001)
        ->and((float) $after->refresh()->value_expected)->toEqualWithDelta(0.225, 0.0001);
});

it('gives a visit back what it brought once funnels are switched on again, however late', function () {
    countByGoals();
    $visit = paidVisit('ann', '20 11:00', [AnalyticsStep::PostVoted], ['opened_at']);
    recordGoals();
    config(['analytics.funnels.enabled' => false]);
    $revalue = fn (): int => app(RevalueOpenVisitsAction::class)->handle(CarbonImmutable::now());
    $revalue();
    expect((float) $visit->refresh()->value_real)->toBe(0.0);

    $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    AnalyticsDirtyDay::query()->delete();
    app()->forgetScopedInstances();
    $revalue();
    expect((float) $visit->refresh()->value_real)->toBe(0.1)
        // Of a day Analytics no longer reads each night.
        ->and(AnalyticsDirtyDay::query()->pluck('day')->map(fn (mixed $day): string => substr((string) $day, 0, 10))->all())->toBe(['2026-11-20']);
});

it('gives back what a visit brought to the last hundredth of a cent, and has its day read once', function () {
    priceGoals([$this->voters->id => '0.0001']);
    countByGoals();
    $visits = array_map(fn (string $browser): TrafficVisit => paidVisit($browser, '20 11:00', [AnalyticsStep::PostVoted], ['opened_at'], ['worth_percent' => 1]), ['ann', 'bob']);
    recordGoals();
    TrafficVisit::query()->update(['value_real' => 0, 'value_expected' => 0]);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00'));
    AnalyticsDirtyDay::query()->delete();
    $marked = 0;
    DB::listen(function (QueryExecuted $query) use (&$marked): void {
        $marked += (int) (str_starts_with($query->sql, 'insert') && str_contains($query->sql, 'analytics_dirty_days'));
    });
    app(RevalueOpenVisitsAction::class)->handle(CarbonImmutable::now());

    expect(array_map(fn (TrafficVisit $visit): float => (float) $visit->refresh()->value_real, $visits))->toBe([0.000001, 0.000001])
        ->and($marked)->toBe(1);
});

it('has Analytics read an old day again once nothing more is expected of its visits', function () {
    $long = keptFunnel('Voted within three months', [FunnelStepType::Landed, FunnelStepType::Voted], ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Quarter)->toArray()]);
    priceGoals([$long->id => '1']);
    $chances = fn (float $chance): TrafficChanceRun => goalChances([builtIn(BuiltInGoal::Account)->id => ['opened' => 0.25], builtIn(BuiltInGoal::Published)->id => ['opened' => 0], builtIn(BuiltInGoal::ReturnedWeek)->id => ['opened' => 0], $long->id => ['opened' => 0.1, 'account' => $chance]]);
    $chances(0.2);
    countByGoals();
    paidVisit('bob', '20 11:00', marks: ['signup_at', 'account_at']);
    $marked = function (string $at): int {
        $this->travelTo(CarbonImmutable::parse($at));
        AnalyticsDirtyDay::query()->delete();
        app(RevalueOpenVisitsAction::class)->handle(CarbonImmutable::now());

        return AnalyticsDirtyDay::query()->count();
    };
    $marked('2026-11-20 13:00:00');

    // A chance that moved is no reason to read the day whole.
    $chances(0.3);
    expect($marked('2027-02-10 12:00:00'))->toBe(0)->and($marked('2027-02-20 12:00:00'))->toBe(1);
});

it('brings the open visits up to date with the goals’ chances at night', function () {
    countByGoals();
    $long = keptFunnel('Voted within three months', [FunnelStepType::Landed, FunnelStepType::Voted], ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Quarter)->toArray()]);
    priceGoals([$this->voters->id => '0.10', $long->id => '1']);
    goalChances([builtIn(BuiltInGoal::Account)->id => ['opened' => 0.25], $long->id => ['opened' => 0.1, 'account' => 0.2]]);
    $open = paidVisit('ann', '20 11:00', visit: ['opened_at' => '2026-11-20 11:00:00']);
    $account = paidVisit('bob', '20 11:00', marks: ['signup_at', 'account_at']);
    $of = fn (TrafficVisit $visit): array => [(float) $visit->refresh()->value_real, (float) $visit->value_expected];

    app(RevalueOpenVisitsAction::class)->handle(CarbonImmutable::now(), byGoals: true);
    expect($of($open))->toBe([0.0, 0.225])->and($of($account))->toBe([0.5, 0.2]);

    // With an account, a visit is read again for as long as a goal has time.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00'));
    app(RevalueOpenVisitsAction::class)->handle(CarbonImmutable::now());
    expect($of($open))->toBe([0.0, 0.0])->and($of($account))->toBe([0.5, 0.2]);
    $this->travelTo(CarbonImmutable::parse('2027-02-20 12:00:00'));
    app(RevalueOpenVisitsAction::class)->handle(CarbonImmutable::now());
    expect($of($account))->toBe([0.5, 0.0]);
});

it('works the goals’ chances out first at night, then what the visits are worth by them', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00'));
    readMoments();
    fortyClicks();
    countByGoals();
    $visit = cameAndDid('ann', '30 10:00', [AnalyticsStep::Arrived], visit: ['game_id' => $this->game->id, 'arrived_at' => '2026-12-31 11:00:00', 'network_day' => '2026-12-31', 'opened_at' => '2026-12-31 11:00:00']);
    app()->forgetScopedInstances();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();

    // 25% × $0.50 + 10% × $1 + 20% × $0.10.
    expect((float) $visit->refresh()->value_expected)->toEqualWithDelta(0.245, 0.0001);
});

it('follows it on the game’s pages and on Value', function () {
    $worth = fn (): string => (string) app(GameWorthQuery::class)->slice($this->game, 1)['steps']['opened']['value'];
    expect($worth())->toBe('0.00000000');
    Livewire::test(GameValue::class, ['record' => $this->game->id])->assertSee('ends up a confirmed account, times what an account brings');

    countByGoals();
    expect($worth())->toBe('0.24500000')
        ->and((string) app(GameWorthQuery::class)->visitor($this->game))->toBe('0.24500000');
    Livewire::test(GameValue::class, ['record' => $this->game->id])
        ->assertSee('for each goal with a price, the chance')
        ->assertSee('$0.50 + 40% Published a post × $1.00 + 50% Came back within a week × $0.20 + 30% Voted within a week × $0.10')
        ->assertSee('$1.03');
    $flow = GameFlow::query()->where('game_id', $this->game->id)->first() ?? GameFlow::factory()->create(['game_id' => $this->game->id]);
    Livewire::test(EditGameFlow::class, ['record' => $this->game->id, 'flow' => $flow->id])->assertOk();
});

it('is switched on Value, once asked, and says which is in force', function () {
    $page = Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load')
        ->assertSee('By accounts')->assertSee('Not in force')
        ->set('prices.account_price', '0.75')
        ->call('askCounting')->assertSee('Count the worth by goals?')->assertSee('a network that bids by value')
        ->call('closeCounting')->assertDontSee('Count the worth by goals?');
    expect(TrafficPriceSet::current()->by_goals)->toBeFalse();

    $page->call('askCounting')->call('countBy', 'goals')->assertDontSee('Count the worth by goals?')
        ->assertSee('Since 20 Nov 12:00 UTC')->assertSet('prices.account_price', '0.75')->assertSet('pricesFrom', TrafficPriceSet::current()->id)
        ->assertSee('The worth counts by goals from here on');
    expect(TrafficPriceSet::current()->by_goals)->toBeTrue();
    Livewire::test(StepWorthComparison::class)->assertSee('In force')->assertDontSee('Not in force')->assertDontSee('Today');

    $page->call('savePrices')->assertSee('Since 20 Nov 12:00 UTC')->call('askCounting')->assertSee('Count by accounts again?')->call('countBy', 'accounts');
    expect(TrafficPriceSet::current()->by_goals)->toBeFalse()->and((float) TrafficPriceSet::current()->account_price)->toBe(0.75);
    $page->call('countBy', 'something else');
    expect(TrafficPriceSet::current()->by_goals)->toBeFalse();
});

it('says on Value that the worth counts by accounts while no goal has a chance counted any more', function () {
    countByGoals();
    Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load')->assertSee('By goals')->assertDontSee('By accounts for now');
    TrafficChanceRun::query()->update(['goals_counted_at' => null]);
    app()->forgetScopedInstances();

    Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load')
        ->assertSee('By accounts for now')
        ->assertSee('Until one succeeds the worth counts by accounts')
        ->assertSee('Count by accounts again');
});

it('changes nothing for whoever is an administrator no more', function () {
    $page = Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load');
    $this->admin->forceFill(['role' => UserRole::User])->save();

    try {
        $page->call('countBy', 'goals');
    } catch (Throwable) {
        // Refused before the action was asked.
    }

    expect(TrafficPriceSet::current()->by_goals)->toBeFalse();
});

it('says on Value what it waits for, and offers nothing while funnels are switched off', function () {
    priceGoals([$this->voters->id => '0.10', votersGoal(['name' => 'Voted twice over'])->id => '0.2']);
    Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load')
        ->assertSee('Not possible yet: no chance is counted of “Voted twice over”')
        ->call('countBy', 'goals');
    expect(TrafficPriceSet::current()->by_goals)->toBeFalse();

    config(['analytics.funnels.enabled' => false]);
    Livewire::test(TrafficSourcesPage::class, ['tab' => 'value'])->call('load')->assertDontSee('What the worth counts')->call('askCounting')->assertSet('asksCounting', false);
});
