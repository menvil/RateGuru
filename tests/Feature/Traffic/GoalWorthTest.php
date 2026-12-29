<?php

use App\Actions\Analytics\DeleteFunnelAction;
use App\Actions\Analytics\SaveFunnelAction;
use App\Actions\Traffic\SaveTrafficPricesAction;
use App\Enums\AnalyticsStep;
use App\Enums\BuiltInGoal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\TrafficChannel;
use App\Enums\TrafficStepValueMode;
use App\Enums\UserRole;
use App\Exceptions\Traffic\CannotManageTrafficException;
use App\Filament\Pages\TrafficSourcesPage;
use App\Livewire\Admin\FunnelList;
use App\Livewire\Admin\FunnelScreen;
use App\Livewire\Admin\StepWorthComparison;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Funnel;
use App\Models\Game;
use App\Models\GameVersion;
use App\Models\TrafficChanceRun;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Models\TrafficSource;
use App\Models\TrafficStepChance;
use App\Models\TrafficStepValue;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitStay;
use App\Models\User;
use App\Queries\Analytics\FunnelQuery;
use App\Queries\Traffic\GoalWorthQuery;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Traffic\Worth\Slice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * What each step is worth by the goals with a price (docs/architecture/
 * traffic.md, "Worth by goals"): their prices beside the three a set always
 * has, the chance of each from every step — each reaching credited to one
 * visit —, worked out nightly and after a change, and both worths side by
 * side on Traffic sources → Value.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00'));
    config(['analytics.funnels.enabled' => true]);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
    $this->source = TrafficSource::factory()->create(['name' => 'PopAds']);
    $this->game = Game::factory()->create(['title' => 'Trust your eyes']);
    readMoments();
});

/** A paid click of a new visitor on the game, matured, that did the steps told a minute apart; the marks are those of the visit's own. */
function paidVisit(string $browser, string $at, array $did = [], array $marks = [], array $visit = []): TrafficVisit
{
    $arrived = CarbonImmutable::parse('2026-11-'.$at, 'UTC');

    return cameAndDid($browser, $at, [AnalyticsStep::Arrived, ...$did], visit: [
        'channel' => TrafficChannel::Network,
        'source_id' => test()->source->id,
        'game_id' => test()->game->id,
        'click_hash' => hash('sha256', $browser.$at),
        'holds_until' => $arrived->addDay(),
        'country' => 'US',
        ...array_fill_keys($marks, $arrived->addMinute()),
        ...$visit,
    ]);
}

/** Voting on a post, within a week of landing. */
function votersGoal(array $attributes = []): Funnel
{
    return keptFunnel('Voted within a week', [FunnelStepType::Landed, FunnelStepType::Voted], ['is_goal' => true, ...$attributes]);
}

function builtIn(BuiltInGoal $goal): Funnel
{
    return Funnel::query()->where('built_in', $goal)->sole();
}

/** The sums of a goal's sample. */
function sampled(Funnel $goal): array
{
    $rows = collect(app(TrafficGoalSampleQuery::class)->rows($goal->counts(), CarbonImmutable::now()));

    return ['visits' => (int) $rows->sum('visits'), 'brought' => (int) $rows->sum('accounts'), 'started' => [(int) $rows->sum('started_n'), (int) $rows->sum('started_x')]];
}

it('counts the visits that brought a goal, of those that reached each step', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted], ['started_at']);
    paidVisit('bob', '05 11:00', [], ['started_at']);
    paidVisit('cat', '05 12:00', [AnalyticsStep::PostVoted]);
    // Not of the sample: a known visitor, a page that never ran, a click not matured, a visit to the rest of the site.
    paidVisit('dan', '05 13:00', [AnalyticsStep::PostVoted], ['started_at'], ['known' => true]);
    paidVisit('eve', '05 14:00', [AnalyticsStep::PostVoted], ['started_at'], ['opened_at' => null]);
    paidVisit('fay', '29 10:00', [AnalyticsStep::PostVoted], ['started_at'], ['holds_until' => '2026-12-28 10:00:00']);
    cameAndDid('gil', '05 15:00', [AnalyticsStep::Arrived, AnalyticsStep::PostVoted]);

    expect(sampled(votersGoal()))->toBe(['visits' => 3, 'brought' => 2, 'started' => [2, 1]]);
});

it('credits a goal to one visit, the last of the new visitor’s it was reached from', function () {
    // Two clicks led to one vote; the visit it was given on is of a visitor known by then.
    paidVisit('ann', '03 10:00', marks: ['started_at']);
    paidVisit('ann', '05 10:00');
    paidVisit('ann', '06 10:00', [AnalyticsStep::PostVoted], visit: ['known' => true]);
    // Each of two votes far apart is its own visit's.
    paidVisit('bob', '03 10:00', [AnalyticsStep::PostVoted]);
    paidVisit('bob', '20 10:00', [AnalyticsStep::PostVoted]);
    $goal = votersGoal();

    expect(sampled($goal))->toBe(['visits' => 4, 'brought' => 3, 'started' => [1, 0]]);

    $any = keptFunnel('Voted and read, in any order', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], order: FunnelOrder::AnyOrder)->toArray()]);
    expect(sampled($any))->toBe(['visits' => 4, 'brought' => 3, 'started' => [1, 0]]);
});

it('tells attempts of steps in any order apart by when the last of them was done', function () {
    cameAndDid('zoe', '01 10:00', [AnalyticsStep::Arrived, AnalyticsStep::PostVoted, AnalyticsStep::Commented]);
    paidVisit('ann', '03 10:00', [AnalyticsStep::PostVoted]);
    // Landed again, and commented: the vote before it counts with either landing, the comment ends both.
    paidVisit('ann', '05 10:00', [AnalyticsStep::Commented], ['started_at']);
    $goal = keptFunnel('All three', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted, FunnelStepType::Commented], order: FunnelOrder::AnyOrder)->toArray()]);

    expect(sampled($goal))->toBe(['visits' => 2, 'brought' => 1, 'started' => [1, 1]]);
});

it('asks of a visit only what it had the whole time for, and of no day before every step was recorded', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    paidVisit('bob', '25 10:00', [AnalyticsStep::PostVoted], visit: ['holds_until' => '2026-12-10 10:00:00']);
    $quarter = keptFunnel('Within 30 days', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Month)->toArray()]);

    expect(sampled(votersGoal())['visits'])->toBe(2)
        // Held until 10 December, the second had three weeks since.
        ->and(sampled($quarter))->toBe(['visits' => 1, 'brought' => 1, 'started' => [0, 0]]);

    paidVisit('cat', '01 10:00');
    app()->forgetScopedInstances();
    // Nobody voted before the 5th: whoever came sooner couldn't have been seen to.
    expect(sampled(Funnel::query()->where('name', 'Voted within a week')->sole())['visits'])->toBe(2);
    // Of a step nobody took yet there is nothing to count from; and nothing is read while the moments aren't up to date.
    $medal = keptFunnel('A medal', [FunnelStepType::Landed, FunnelStepType::MedalEarned], ['is_goal' => true]);
    expect(app(TrafficGoalSampleQuery::class)->rows($medal->counts(), CarbonImmutable::now()))->toBe([]);
    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    expect(app(TrafficGoalSampleQuery::class)->rows($medal->counts(), CarbonImmutable::now()))->toBeNull();
});

it('asks a vote of no visit from before guests’ votes were recorded, or since they are gone', function () {
    $since = fn (Funnel $goal, string $now = '2026-12-31 12:00'): ?array => app(FunnelQuery::class)->recordedWholeSince($goal->counts(), CarbonImmutable::parse($now));
    // A member's vote is kept for long, a guest's for 90 days.
    cameAndDid('zoe', '01 09:00', [AnalyticsStep::Arrived]);
    moment(browserKey('zoe'), AnalyticsStep::PostVoted, CarbonImmutable::parse('2026-06-15 10:00:00'), ['subject' => 1]);
    moment(browserKey('zoe'), AnalyticsStep::PostRated, CarbonImmutable::parse('2026-06-15 10:00:00'), ['subject' => 1]);
    paidVisit('ann', '02 10:00');
    paidVisit('bob', '10 10:00', [AnalyticsStep::GuestVoted]);
    paidVisit('cat', '12 10:00', [AnalyticsStep::GuestRated]);
    $goal = votersGoal();

    expect(app(FunnelQuery::class)->recordedSince($goal->counts()))->toBe(['2026-11-01', '2026-06-15'])
        ->and($since($goal))->toBe(['any' => '2026-11-10', 'held' => '2026-11-10'])
        // Kept since one day, both of them, though nobody rated until later.
        ->and($since(Funnel::query()->where('built_in', BuiltInGoal::Rated)->sole())['any'])->toBe('2026-11-10')
        ->and(sampled($goal))->toBe(['visits' => 2, 'brought' => 2, 'started' => [0, 0]]);

    // A post shared for the first time long after posts are kept: seldom, not unrecorded.
    moment(browserKey('cat'), AnalyticsStep::PostShared, CarbonImmutable::parse('2026-12-20 10:00:00'), ['subject' => 1]);
    moment(browserKey('zoe'), AnalyticsStep::PostOpened, CarbonImmutable::parse('2026-11-02 10:00:00'), ['subject' => 1]);
    app()->forgetScopedInstances();
    expect($since(keptFunnel('Shares', [FunnelStepType::Landed, FunnelStepType::PostShared], ['is_goal' => true]))['any'])->toBe('2026-11-02');

    // None of a guest's at all: any there were would be gone after 90 days.
    AnalyticsMoment::query()->whereIn('step', [AnalyticsStep::GuestVoted, AnalyticsStep::GuestRated])->delete();
    app()->forgetScopedInstances();
    expect($since($goal)['any'])->toBe('2026-11-01')->and($since($goal, '2027-02-20')['any'])->toBe('2026-11-22');
});

it('asks a return of a paid click only since the stays under one are kept, and of any other visit as before', function () {
    $goal = Funnel::query()->where('built_in', BuiltInGoal::ReturnedWeek)->sole();
    $unpaid = ['holds_until' => null, 'channel' => TrafficChannel::Search, 'source_id' => null, 'click_hash' => null];
    paidVisit('ann', '02 10:00', [AnalyticsStep::SignedUp], visit: $unpaid);
    paidVisit('ann', '04 10:00', visit: [...$unpaid, 'known' => true]);
    paidVisit('bob', '03 10:00');
    $click = paidVisit('cat', '08 10:00');
    paidVisit('dan', '09 10:00');

    expect(sampled($goal))->toMatchArray(['visits' => 1, 'brought' => 1]);

    TrafficVisitStay::query()->create(['visit_id' => $click->id, 'began_at' => '2026-11-08 20:00:00', 'last_at' => '2026-11-08 20:01:00']);
    expect(sampled($goal))->toMatchArray(['visits' => 3, 'brought' => 1]);
});

it('counts each time a person got there, but for what two of them share', function (FunnelOrder $order, array $steps, array $visits, int $times) {
    $goal = keptFunnel('Any', attributes: ['is_goal' => true, 'definition' => funnelOf($steps, order: $order)->toArray()]);
    // Every step recorded since before the first visit.
    cameAndDid('zoe', '01 09:00', [AnalyticsStep::PostOpened, AnalyticsStep::GuestVoted, AnalyticsStep::Commented]);

    foreach ($visits as $day => $did) {
        $visit = paidVisit('ann', '0'.($day + 3).' 10:00');
        TrafficVisitStay::query()->create(['visit_id' => $visit->id, 'began_at' => $visit->arrived_at, 'last_at' => $visit->arrived_at]);

        foreach ($did as $minute => [$step, $post]) {
            moment(browserKey('ann'), $step, CarbonImmutable::parse('2026-11-0'.($day + 3).' 10:01:00')->addMinutes($minute), ['visit_id' => $visit->id, 'session_id' => $visit->id, 'subject' => $post]);
        }
    }

    expect(sampled($goal)['brought'])->toBe($times);
})->with(function (): array {
    $opened = fn (int $post): array => [AnalyticsStep::PostOpened, $post];
    $voted = fn (int ...$posts): array => array_map(fn (int $post): array => [AnalyticsStep::PostVoted, $post], $posts);
    $said = [AnalyticsStep::Commented, 1];
    $started = [[AnalyticsStep::GameStarted, 1]];
    $read = [FunnelStepType::PostOpened, FunnelStepType::Voted];
    $three = [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::Voted, ['times' => 3])];
    $posts = [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::PostOpened, ['post' => 1]), FunnelStep::of(FunnelStepType::PostOpened, ['post' => 2])];

    return [
        'any order, both in each visit' => [FunnelOrder::AnyOrder, $read, [[$opened(1), ...$voted(1)], [$opened(2), ...$voted(2)]], 2],
        'any order, one vote for two posts opened' => [FunnelOrder::AnyOrder, $read, [[$opened(1), ...$voted(1)], [$opened(2)]], 1],
        'any order, the vote before the post' => [FunnelOrder::AnyOrder, $read, [$voted(1), [$opened(2)]], 1],
        'any order, three posts and two votes' => [FunnelOrder::AnyOrder, $read, [[$opened(1), ...$voted(1)], [$opened(2)], [$opened(3), ...$voted(3)]], 2],
        'in order, the next begun before the last was over' => [FunnelOrder::InOrder, [FunnelStepType::Landed, FunnelStepType::Voted, FunnelStepType::Commented], [$voted(1), [$said, ...$voted(2), $said]], 2],
        'in order, posts of their own, which nothing can share' => [FunnelOrder::InOrder, $posts, [[$opened(1)], [$opened(2), $opened(1), $opened(2)]], 2],
        'in order, any post twice' => [FunnelOrder::InOrder, [FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::PostOpened], [[$opened(1)], [$opened(2), $opened(1), $opened(2)]], 1],
        'three votes, four over two visits' => [FunnelOrder::InOrder, $three, [$voted(1), $voted(2, 3, 4)], 1],
        'three votes, six over three visits' => [FunnelOrder::InOrder, $three, [$voted(1), $voted(2, 3), $voted(4, 5, 6)], 2],
        'three votes, one a visit' => [FunnelOrder::InOrder, $three, [$voted(1), $voted(2), $voted(3), $voted(4), $voted(5), $voted(6)], 2],
        'back two days later, a visit a day' => [FunnelOrder::InOrder, [FunnelStepType::Landed, FunnelStep::of(FunnelStepType::CameBack, ['from_day' => 2])], [[], [], [], []], 2],
        'a game after a game, three of them' => [FunnelOrder::InOrder, [FunnelStepType::GameStarted, FunnelStepType::GameStarted], [$started, $started, $started], 2],
    ];
});

it('walks along more times of one person than a database takes turns', function () {
    $goal = keptFunnel('Read and voted', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::PostOpened, FunnelStepType::Voted], order: FunnelOrder::AnyOrder)->toArray()]);
    $first = paidVisit('ann', '03 10:00');
    $last = paidVisit('ann', '04 10:00');
    $rows = [];

    // Opened and voted on six hundred posts, then on one more the day after: each time shares its beginning with the one before it.
    foreach ([...array_fill(0, 600, $first), $last] as $n => $visit) {
        foreach ([AnalyticsStep::PostOpened, AnalyticsStep::PostVoted] as $later => $step) {
            $rows[] = moment(browserKey('ann'), $step, $visit->arrived_at->addSeconds(1 + 2 * ($n % 600) + $later), ['visit_id' => $visit->id, 'session_id' => $visit->id, 'subject' => $n + 1]);
        }
    }

    expect($rows)->toHaveCount(1202)->and(sampled($goal)['brought'])->toBe(2);
});

it('counts nothing twice where a walk is begun anew', function () {
    $goal = keptFunnel('Read and voted', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::PostOpened, FunnelStepType::Voted], order: FunnelOrder::AnyOrder)->toArray()]);
    $first = paidVisit('ann', '03 10:00');
    $last = paidVisit('ann', '03 11:00');

    // A post, a vote, a post, a vote… a second apart: a time ends each second from the second on, and shares what it began with. The 500th ends on the later visit.
    foreach (range(1, 501) as $second) {
        $visit = $second < 500 ? $first : $last;
        moment(browserKey('ann'), $second % 2 === 1 ? AnalyticsStep::PostOpened : AnalyticsStep::PostVoted, CarbonImmutable::parse('2026-11-03 12:00:00')->addSeconds($second), ['visit_id' => $visit->id, 'session_id' => $visit->id, 'subject' => $second]);
    }

    expect(sampled($goal)['brought'])->toBe(1);
});

it('leaves a goal to the last visit it was reached from, though that one hasn’t matured yet', function () {
    cameAndDid('zoe', '01 09:00', [AnalyticsStep::Arrived, AnalyticsStep::PostVoted]);
    paidVisit('ann', '15 10:00', visit: ['holds_until' => null, 'channel' => TrafficChannel::Search, 'source_id' => null, 'click_hash' => null]);
    $later = paidVisit('ann', '20 10:00', [AnalyticsStep::PostVoted], visit: ['holds_until' => null, 'channel' => TrafficChannel::Search, 'source_id' => null, 'click_hash' => null]);
    $goal = votersGoal();
    $this->travelTo($later->arrived_at->addDays(12));
    readMoments();
    expect(sampled($goal))->toMatchArray(['visits' => 1, 'brought' => 0]);

    $this->travel(5)->days();
    readMoments();
    expect(sampled($goal))->toMatchArray(['visits' => 2, 'brought' => 1]);
});

it('asks as much of the database however many visits there are', function () {
    $goal = votersGoal()->counts();
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    $asked = function () use ($goal): int {
        app()->forgetScopedInstances();
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(TrafficGoalSampleQuery::class)->rows($goal, CarbonImmutable::now());

        return count(DB::getQueryLog());
    };
    $one = $asked();

    foreach (range(1, 12) as $n) {
        paidVisit('p'.$n, '06 10:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), [AnalyticsStep::PostVoted]);
    }

    expect($asked())->toBe($one)->and($one)->toBeLessThan(12);
});

it('says of a goal nothing could ever tell it of that its time is too long', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    $goal = keptFunnel('Votes within a quarter', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Quarter)->toArray()]);
    priceGoals([$goal->id => '0.0004']);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();

    Livewire::test(StepWorthComparison::class)->assertSee('“Votes within a quarter” can’t be counted: by the time a visit had all the time it gives');
    // What a set of prices says it changed, to the last decimal it has.
    expect(TrafficPriceSet::current()->summary)->toContain('“Votes within a quarter” $0.0004')
        ->and(TrafficGoalSampleQuery::isOutOfReach(funnelOf([FunnelStepType::SignedUp, FunnelStepType::Confirmed], FunnelWindow::Quarter)))->toBeFalse()
        ->and(TrafficGoalSampleQuery::isOutOfReach(funnelOf([FunnelStepType::FirstPost, FunnelStepType::Confirmed], FunnelWindow::Quarter)))->toBeTrue();
});

it('waits longer for a goal that begins with an account’s own step', function () {
    // Signed up from it six days later, with thirty days for the post: over once the visit had 44.
    $goal = keptFunnel('Posts after signing up', attributes: ['is_goal' => true, 'definition' => funnelOf([FunnelStepType::SignedUp, FunnelStepType::FirstPost], FunnelWindow::Month)->toArray()]);
    cameAndDid('zoe', '01 09:00', [AnalyticsStep::Arrived, AnalyticsStep::SignedUp, AnalyticsStep::FirstPost]);
    paidVisit('ann', '10 10:00', visit: ['holds_until' => null, 'channel' => TrafficChannel::Search, 'source_id' => null, 'click_hash' => null]);
    paidVisit('bob', '20 10:00', visit: ['holds_until' => null, 'channel' => TrafficChannel::Search, 'source_id' => null, 'click_hash' => null]);

    expect(sampled($goal)['visits'])->toBe(1);
});

it('says a goal is counted only once it is, and tries one that fails three times', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    $goal = votersGoal();
    priceGoals([$goal->id => '0.10']);
    Exceptions::fake();
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        throw_if($fails && str_contains($query->sql, 'brought_by') && in_array('post_voted', $query->bindings, true), new RuntimeException('Too long.'));
    });
    $this->artisan('traffic:work-out-worth')->assertSuccessful()->expectsOutputToContain('The chances of 3 goals worked out.');

    expect(TrafficChanceRun::query()->sole()->goals)->not->toHaveKey($goal->id);
    Livewire::test(StepWorthComparison::class)->assertSee('“Voted within a week” is being counted');

    $this->artisan('traffic:work-out-worth --when-changed')->assertSuccessful();
    $this->artisan('traffic:work-out-worth --when-changed')->assertSuccessful();
    $this->artisan('traffic:work-out-worth --when-changed')->assertSuccessful()->doesntExpectOutputToContain('worked out');
    Exceptions::assertReportedCount(3);
    Livewire::test(StepWorthComparison::class)->assertSee('“Voted within a week” couldn’t be counted');

    // The next night asks again.
    $fails = false;
    $this->artisan('traffic:work-out-worth')->assertSuccessful()->expectsOutputToContain('The chances of 4 goals worked out.');
    Livewire::test(StepWorthComparison::class)->assertDontSee('couldn’t be counted')->assertDontSee('being counted');
});

it('pays the return bonus for a return within the week, as today’s worth does', function () {
    foreach (range(1, 10) as $n) {
        $at = CarbonImmutable::parse('2026-11-05 10:00:00')->addMinutes($n);
        $visit = paidVisit('p'.$n, '05 10:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), [AnalyticsStep::SignedUp, AnalyticsStep::Confirmed], ['signup_at', 'account_at', 'returned_at']);
        moment(browserKey('p'.$n), AnalyticsStep::Arrived, $at->addDays(3), ['visit_id' => $visit->id, 'session_id' => $visit->id]);
        TrafficVisitStay::query()->create(['visit_id' => $visit->id, 'began_at' => $at->addHours(2), 'last_at' => $at->addHours(2)]);
    }

    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $steps = app(GoalWorthQuery::class)->compare(Slice::site(), 1)['steps'];

    expect((string) $steps['opened']['today'])->toBe('0.70000000')->and((string) $steps['opened']['byGoals'])->toBe('0.70000000');
});

it('lists a step with a worth set by hand, though neither way finds it any', function () {
    TrafficStepValue::query()->create(['game_id' => $this->game->id, 'step' => 'shared', 'value' => '0.05', 'mode' => TrafficStepValueMode::Always, 'set_by_user_id' => $this->admin->id]);
    fortyClicks();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();

    $rows = array_column(Livewire::test(StepWorthComparison::class)->set('of', (string) $this->game->id)->viewData('rows'), null, 'step');
    expect($rows['shared']['byHand'])->toBe('$0.0500')->and($rows['shared']['today'])->toBe('$0');
});

it('works out the chances of every goal with a price at night, beside those of an account', function () {
    $goal = votersGoal();
    priceGoals([$goal->id => '0.10']);

    foreach (range(1, 40) as $n) {
        paidVisit('p'.$n, '05 10:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), $n <= 10 ? [AnalyticsStep::PostVoted] : [], $n <= 20 ? ['started_at'] : []);
    }

    $this->artisan('traffic:work-out-worth')->assertSuccessful()->expectsOutputToContain('The chances of 4 goals worked out.');

    $run = TrafficChanceRun::query()->sole();
    $site = TrafficGoalChance::query()->where('goal_id', $goal->id)->where('slice_key', '*')->get()->keyBy('step');

    expect($run->goals)->toHaveKeys([$goal->id, builtIn(BuiltInGoal::Account)->id, builtIn(BuiltInGoal::Published)->id, builtIn(BuiltInGoal::ReturnedWeek)->id])
        ->and($run->goals_counted_at)->not->toBeNull()
        ->and([$site['opened']->visitors, $site['opened']->reached, (float) $site['opened']->chance, $site['opened']->thin])->toBe([40, 10, 0.25, true])
        ->and((float) $site['started']->chance)->toBe(0.5)
        // Shrunk towards the site as an account's chance is: (10 + 30) / (40 + 30 / 0.25).
        ->and((float) TrafficGoalChance::query()->where('goal_id', $goal->id)->where('slice_key', 'g'.$this->game->id)->where('step', 'opened')->sole()->chance)->toBe(0.25)
        // Nobody has confirmed an account yet, so there is nothing to count that goal from, and today's worth is as it was.
        ->and(TrafficGoalChance::query()->where('goal_id', builtIn(BuiltInGoal::Account)->id)->exists())->toBeFalse()
        ->and(TrafficStepChance::query()->where('run_id', $run->id)->where('slice_key', '*')->where('step', 'opened')->sole()->chance)->toBe('0.00000000');
});

it('works them out again within minutes of a change of the goals or their prices, and only then', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $again = fn (): int => tap(TrafficChanceRun::query()->sole()->goals_counted_at, fn () => $this->travel(5)->minutes() || readMoments() || app()->forgetScopedInstances() || $this->artisan('traffic:work-out-worth --when-changed')->assertSuccessful())
        ->equalTo(TrafficChanceRun::query()->sole()->goals_counted_at) ? 0 : 1;

    expect($again())->toBe(0);

    $goal = votersGoal();
    priceGoals([$goal->id => '0.10']);
    expect($again())->toBe(1)->and($again())->toBe(0)
        ->and(TrafficGoalChance::query()->where('goal_id', $goal->id)->exists())->toBeTrue();

    // Another price alone moves no chance; another definition does.
    priceGoals([$goal->id => '0.20']);
    expect($again())->toBe(0);
    app(SaveFunnelAction::class)->handle($this->admin, $goal->id, ['name' => $goal->name, 'is_goal' => true, 'definition' => funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Day)->toArray()], $goal->lock_version);
    expect($again())->toBe(1);

    priceGoals([]);
    // Nothing is counted for a price taken off: its chances go.
    expect($again())->toBe(0)->and(TrafficGoalChance::query()->where('goal_id', $goal->id)->exists())->toBeFalse()
        ->and(TrafficChanceRun::query()->sole()->goals)->not->toHaveKey($goal->id);
});

it('counts a goal later in the day of the visits the night’s chances are of', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    // Has had the goal's week an hour after the night's run.
    paidVisit('bob', '18 13:00', [AnalyticsStep::PostVoted], visit: ['holds_until' => '2026-12-24 13:00:00']);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $goal = votersGoal();
    priceGoals([$goal->id => '0.10']);
    $this->travel(3)->hours();
    readMoments();
    app()->forgetScopedInstances();
    $this->artisan('traffic:work-out-worth --when-changed')->assertSuccessful()->expectsOutputToContain('worked out');
    $visits = fn (): int => TrafficGoalChance::query()->where(['goal_id' => $goal->id, 'slice_key' => '*', 'step' => 'opened'])->orderByDesc('run_id')->firstOrFail()->visitors;

    expect(TrafficChanceRun::query()->count())->toBe(1)->and($visits())->toBe(1);

    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    expect($visits())->toBe(2);
});

it('waits for the moments to be up to date, and leaves goals alone while funnels are switched off', function () {
    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    $this->artisan('traffic:work-out-worth')->assertSuccessful()->expectsOutputToContain('wait for the moments');
    expect(TrafficChanceRun::query()->sole()->goals_counted_at)->toBeNull();

    config(['analytics.funnels.enabled' => false]);
    $this->artisan('traffic:work-out-worth --when-changed')->assertSuccessful()->doesntExpectOutputToContain('wait for the moments');
    expect(TrafficChanceRun::query()->sole()->goals_counted_at)->toBeNull();
});

it('keeps the chances of the goals of the last runs alone', function () {
    paidVisit('ann', '05 10:00', [AnalyticsStep::PostVoted]);
    priceGoals([votersGoal()->id => '0.10']);

    foreach (range(1, 5) as $night) {
        $this->artisan('traffic:work-out-worth')->assertSuccessful();
    }

    expect(TrafficGoalChance::query()->distinct()->orderBy('run_id')->pluck('run_id')->all())->toBe(TrafficChanceRun::query()->orderByDesc('id')->limit(3)->pluck('id')->reverse()->values()->all());
});

it('keeps the price of a goal in a new set, carries it over every other save, and takes it away when blank', function () {
    $goal = votersGoal();
    $first = TrafficPriceSet::current();
    $second = priceGoals([$goal->id => ' 0.05 ', builtIn(BuiltInGoal::Medal)->id => '']);

    expect($first->fresh()->goalPrices())->toBe([])
        ->and($second->goalPrices())->toBe([$goal->id => '0.0500'])
        ->and($second->summary)->toContain('“Voted within a week” $0.05')
        ->and(app(SaveTrafficPricesAction::class)->groups($this->admin, [['key' => 'all', 'name' => 'All', 'percent' => 100, 'countries' => []]], $second->id)->goalPrices())->toBe([$goal->id => '0.0500']);

    $third = TrafficPriceSet::current();
    $fourth = app(SaveTrafficPricesAction::class)->prices($this->admin, ['account_price' => '1', 'post_bonus' => '1', 'returned_bonus' => '0.2', 'login_price' => '0'], $third->id);
    expect($fourth->goalPrices())->toBe([$goal->id => '0.0500']);

    $fifth = priceGoals([$goal->id => '']);
    expect($fifth->goalPrices())->toBe([])->and($fifth->goal_prices)->toBeNull()->and($fifth->summary)->toContain('“Voted within a week” has no price any more');
});

it('prices only goals, and never the three with a price of their own', function (Closure $which, string $price, string $says) {
    expect(fn () => priceGoals([$which() => $price]))->toThrow(ValidationException::class, $says)
        ->and(TrafficPriceSet::query()->count())->toBe(1);
})->with([
    'a plain funnel' => [fn (): int => keptFunnel('Not a goal')->id, '0.1', 'Only a goal of Analytics'],
    'one that isn’t there' => [fn (): int => 999999, '0.1', 'Only a goal of Analytics'],
    'no number' => [fn (): string => 'x', '0.1', 'Only a goal of Analytics'],
    'the confirmed account' => [fn (): int => builtIn(BuiltInGoal::Account)->id, '0.1', 'Only a goal of Analytics'],
    'a word' => [fn (): int => votersGoal()->id, 'ten', 'price of Voted within a week'],
    'less than is kept' => [fn (): int => votersGoal()->id, '0.00004', 'four decimals at most'],
    'less than nothing' => [fn (): int => votersGoal()->id, '-1', 'price of Voted within a week'],
]);

it('keeps a goal with a price a goal, until its price is taken off', function () {
    $goal = votersGoal();
    priceGoals([$goal->id => '0.05']);

    expect(fn () => app(DeleteFunnelAction::class)->handle($this->admin, $goal->id))->toThrow(CannotManageTrafficException::class, '“Voted within a week” has a price.')
        ->and(fn () => app(SaveFunnelAction::class)->handle($this->admin, $goal->id, ['name' => $goal->name, 'is_goal' => false, 'definition' => $goal->definition], $goal->lock_version))
        ->toThrow(CannotManageTrafficException::class, 'has a price');

    Livewire::test(FunnelScreen::class, ['funnelId' => $goal->id])->assertSee('Worth $0.05')->assertSee('It has a price. Take it off');
    Livewire::test(FunnelScreen::class, ['funnelId' => builtIn(BuiltInGoal::Account)->id])->assertSee('Worth $0.50');
    Livewire::test(FunnelList::class)->assertSee('Worth $0.05');

    priceGoals([]);
    app(DeleteFunnelAction::class)->handle($this->admin, $goal->id);
    expect($goal->fresh()->trashed())->toBeTrue();
});

/** Forty clicks: ten confirmed an account, four of them published a post, eight voted; twenty started the game, all of those who confirmed among them. */
function fortyClicks(): void
{
    foreach (range(1, 40) as $n) {
        $did = [
            ...($n <= 10 ? [AnalyticsStep::SignedUp, AnalyticsStep::Confirmed] : []),
            ...($n <= 4 ? [AnalyticsStep::FirstPost] : []),
            ...($n > 30 && $n <= 38 ? [AnalyticsStep::PostVoted] : []),
        ];
        $marks = [...($n <= 20 ? ['started_at'] : []), ...($n <= 10 ? ['signup_at', 'account_at'] : []), ...($n <= 4 ? ['post_published_at'] : [])];
        $click = paidVisit('p'.$n, '05 10:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT), $did, $marks);
    }

    // The stays under a click are kept by then: who came back would have been seen to.
    TrafficVisitStay::query()->create(['visit_id' => $click->id, 'began_at' => '2026-11-05 20:00:00', 'last_at' => '2026-11-05 20:00:00']);
}

it('works out each step both ways: the same where the goals are the three it is made of', function () {
    fortyClicks();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $steps = app(GoalWorthQuery::class)->compare(Slice::site(), 1)['steps'];

    // 25% × $0.50 + 10% × $1.
    expect((string) $steps['opened']['byGoals'])->toBe('0.22500000')
        ->and((string) $steps['opened']['today'])->toBe('0.22500000')
        ->and((string) $steps['account']['byGoals'])->toBe('0.90000000')
        ->and((string) $steps['account']['today'])->toBe('0.90000000')
        ->and($steps)->not->toHaveKey('login');
});

it('adds what the other goals with a price bring, and tells their part', function () {
    $goal = votersGoal();
    priceGoals([$goal->id => '0.10']);
    fortyClicks();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $read = app(GoalWorthQuery::class)->compare(Slice::site(), 1);
    $parts = collect($read['steps']['opened']['parts'])->keyBy(fn (array $part): string => $part['goal']->goal->name);

    // 20% × $0.10 more.
    expect((string) $read['steps']['opened']['byGoals'])->toBe('0.24500000')
        ->and((string) $read['steps']['opened']['today'])->toBe('0.22500000')
        ->and($parts->keys()->all())->toBe(['Account confirmed', 'Published a post', 'Came back within a week', 'Voted within a week'])
        ->and($parts['Voted within a week']['today'])->toBeNull()
        ->and($parts['Published a post']['chance'])->toBe(0.1)
        ->and($parts['Published a post']['today']['chance'])->toEqualWithDelta(0.1, 1e-9)
        // Nobody who started the game voted: that step is worth none of it.
        ->and((string) $read['steps']['started']['byGoals'])->toBe('0.45000000');
});

it('counts a source’s own account price and the share of its country group', function () {
    $set = TrafficPriceSet::current();
    app(SaveTrafficPricesAction::class)->prices($this->admin, $set->only(['account_price', 'post_bonus', 'returned_bonus', 'login_price']), $set->id, [$this->source->id => '2']);
    fortyClicks();
    TrafficVisit::query()->update(['country' => 'FR']);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();

    $source = app(GoalWorthQuery::class)->compare(new Slice(sourceId: $this->source->id), 1);
    // (25% × $2 + 10% × $1) at 60%.
    expect($source['percent'])->toBe(60)->and((string) $source['steps']['opened']['byGoals'])->toBe('0.36000000')
        ->and((string) app(GoalWorthQuery::class)->compare(new Slice(sourceId: $this->source->id, group: 't1'), 1)['percent'])->toBe('100');
});

it('shows both on Value, for the game, source, device and countries chosen', function () {
    GameVersion::factory()->create(['game_id' => $this->game->id, 'round_count' => 3]);
    $goal = votersGoal();
    priceGoals([$goal->id => '0.10']);
    fortyClicks();
    TrafficVisit::query()->where('started_at', '!=', null)->update(['rounds_answered' => 2]);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();

    $table = Livewire::test(StepWorthComparison::class)
        ->assertSeeInOrder(['Voted within a week', '$0.10', 'today —'])
        ->assertSee('Fewer than 30 visits brought')->assertSee('from 40 visits of this slice');
    $rows = collect($table->viewData('rows'))->keyBy('step');
    expect([$rows['opened']['byGoals'], $rows['opened']['today'], $rows['opened']['difference'], $rows['opened']['percent']])->toBe(['$0.245', '$0.225', '+$0.0200', '+8.9%'])
        ->and($rows->keys()->all())->toBe(['opened', 'started', 'signup', 'account']);

    $table->set('of', (string) $this->game->id)->assertSee('Round 2 answered');
    $table->set('source', 's'.$this->source->id)->set('device', 'mobile')->set('group', 't1')->assertSet('source', 's'.$this->source->id)->assertSee('lean on the level above');
    // What it can't be narrowed to is everything.
    $table->set('of', '999999')->assertSet('of', '')->set('source', ['s1'])->assertSet('source', '')->set('device', 'fridge')->assertSet('device', '')->set('group', 'none')->assertSet('group', '');
});

it('says what isn’t counted yet, and what there is nothing to count from', function () {
    Livewire::test(StepWorthComparison::class)->assertSee('weren’t counted yet');

    fortyClicks();
    $medal = builtIn(BuiltInGoal::Medal);
    priceGoals([$medal->id => '0.10']);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    // Forty were there long enough to come back, and none did: that is a chance, though of few.
    Livewire::test(StepWorthComparison::class)->assertSee('Nothing to count “Earned a medal” from yet')->assertSee('“Published a post” and “Came back within a week”: those chances can still move')->assertDontSee('being counted');

    priceGoals([$medal->id => '0.10', votersGoal()->id => '0.10']);
    Livewire::test(StepWorthComparison::class)->assertSee('“Voted within a week” is being counted');
});

it('says what the newest run couldn’t count, over the figures of the one before', function () {
    fortyClicks();
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $priced = Funnel::query()->whereNotNull('built_in')->get()->filter(fn (Funnel $goal): bool => $goal->built_in->price() !== null);
    TrafficChanceRun::query()->forceCreate([
        'status' => 'finished', 'reason' => 'nightly', 'price_set_id' => TrafficPriceSet::current()->id, 'matured_before' => now(), 'started_at' => now(), 'finished_at' => now(),
        'goals_failed' => $priced->mapWithKeys(fn (Funnel $goal): array => [$goal->id => [$goal->lock_version, 3]])->all(),
    ]);

    Livewire::test(StepWorthComparison::class)->assertSee('couldn’t be counted. Another try is made tonight')->assertSee('from 40 visits of this slice');
});

it('says what an account is paid by the source chosen, and by all of them on average', function () {
    $set = TrafficPriceSet::current();
    app(SaveTrafficPricesAction::class)->prices($this->admin, $set->only(['account_price', 'post_bonus', 'returned_bonus', 'login_price']), $set->id, [$this->source->id => '2']);
    fortyClicks();
    // One of the ten accounts came by itself.
    TrafficVisit::query()->whereNotNull('account_at')->first()->update(['source_id' => null, 'channel' => TrafficChannel::Search]);
    $this->artisan('traffic:work-out-worth')->assertSuccessful();
    $price = fn (string $source): string => Livewire::test(StepWorthComparison::class)->set('source', $source)->viewData('goals')[0]['price'];

    expect($price('s'.$this->source->id))->toBe('$2.00')
        ->and($price('c:search'))->toBe('$0.50')
        ->and($price(''))->toBe('$1.85 on average');
});

it('lets the price of a goal deleted while it was typed be taken off', function () {
    $goal = votersGoal();
    $page = Livewire::withQueryParams(['tab' => 'value'])->test(TrafficSourcesPage::class)->call('load')
        ->call('addGoalPrice', $goal->id)->set('goalPrices.'.$goal->id, '0.05')->assertDontSee('A goal no longer there');
    app(DeleteFunnelAction::class)->handle($this->admin, $goal->id);

    $page->call('savePrices')->assertHasErrors('goal_prices.'.$goal->id)->assertSee('A goal no longer there')
        ->call('removeGoalPrice', $goal->id)->assertDontSee('A goal no longer there')
        ->set('prices.account_price', '0.75')->call('savePrices')->assertHasNoErrors();
    expect(TrafficPriceSet::current()->goalPrices())->toBe([])->and((string) TrafficPriceSet::current()->account_price)->toBe('0.7500');
});

it('gives goals prices on Value with the others, and takes them off', function () {
    $goal = votersGoal();
    $page = Livewire::withQueryParams(['tab' => 'value'])->test(TrafficSourcesPage::class)->call('load')
        ->assertSee('Other goals with a price')->assertSeeLivewire(StepWorthComparison::class)
        ->call('addGoalPrice', (string) $goal->id)->assertSet('goalPrices', [$goal->id => ''])
        // Not one of the three above, nor anything that is no goal.
        ->call('addGoalPrice', builtIn(BuiltInGoal::Account)->id)->call('addGoalPrice', 'x')->call('addGoalPrice', 999999)->assertSet('goalPrices', [$goal->id => ''])
        ->set('goalPrices.'.$goal->id, 'ten')->call('savePrices')->assertHasErrors('goal_prices.'.$goal->id)
        ->set('goalPrices.'.$goal->id, '0.05')->call('savePrices')->assertHasNoErrors()->assertSet('goalPrices', [$goal->id => '0.05']);
    expect(TrafficPriceSet::current()->goalPrices())->toBe([$goal->id => '0.0500']);

    $page->call('removeGoalPrice', $goal->id)->call('savePrices')->assertSet('goalPrices', []);
    expect(TrafficPriceSet::current()->goalPrices())->toBe([]);
});

it('leaves Value as it was while funnels are switched off, and the prices of goals kept', function () {
    $goal = votersGoal();
    priceGoals([$goal->id => '0.05']);
    config(['analytics.funnels.enabled' => false]);

    Livewire::withQueryParams(['tab' => 'value'])->test(TrafficSourcesPage::class)->call('load')
        ->assertDontSee('Other goals with a price')->assertDontSeeLivewire(StepWorthComparison::class)
        ->set('prices.account_price', '0.75')->call('savePrices')->assertHasNoErrors();
    expect(TrafficPriceSet::current()->goalPrices())->toBe([$goal->id => '0.0500']);
});

it('answers only who may open Traffic sources, and nobody while funnels are switched off', function () {
    config(['analytics.funnels.enabled' => false]);
    Livewire::test(StepWorthComparison::class)->assertForbidden();
    config(['analytics.funnels.enabled' => true]);
    $this->actingAs(User::factory()->create(['role' => UserRole::Moderator]));
    Livewire::test(StepWorthComparison::class)->assertForbidden();
});
