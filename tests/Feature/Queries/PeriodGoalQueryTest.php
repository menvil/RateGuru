<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Enums\GameAudience;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\Game;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameTrafficPeriod;
use App\Queries\Analytics\PeriodGoalQuery;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;

/*
 * How many of a traffic period's visitors reached a goal, by version: each
 * once, by any play begun on their assignment, wherever they reached it.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    $this->game = Game::factory()->create();
    $this->period = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-02 09:00:00', '2026-11-20 09:00:00');
    readMoments();
});

/** @return array<int, int> how many reached it, by the version's number */
function reachedIn(GameTrafficPeriod $period, FunnelDefinition $goal): array
{
    $reached = app(PeriodGoalQuery::class)->reached($period, $goal->fromGame($period->game_id), CarbonImmutable::now()) ?? throw new RuntimeException('The moments are not read.');
    ksort($reached);

    return collect($reached)->mapWithKeys(fn (int $people, int $version): array => [$period->versions->firstWhere('id', $version)->number => $people])->all();
}

/** The visit the last play of an assignment was begun on. */
function visitPlayedOn(GameAssignment $assignment): int
{
    return (int) GameAttempt::query()->where('assignment_id', $assignment->id)->latest('id')->value('traffic_visit_id');
}

it('counts the visitors of each version who reached it from their start of the game', function () {
    $goal = funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp]);

    foreach ([[1, '03 10:00', '04 10:00'], [1, '19 23:00', '26 22:00'], [2, '05 10:00', '05 10:20'], [2, '05 10:00', '13 10:00'], [2, '05 10:00', null]] as $person => [$version, $started, $signedUp]) {
        playerInPeriod($this->period, $version, $person + 1, $started);

        if ($signedUp !== null) {
            moment($person + 1, AnalyticsStep::SignedUp, $signedUp);
        }
    }

    // Given a version and never started: no play, no goal. And a visitor of another period.
    periodVisitor($this->period, $this->period->versions[0]);
    moment(20, AnalyticsStep::SignedUp, '05 10:20');
    $other = comparisonPeriod($this->game, [1 => 100], '2026-11-01 09:00:00');
    playerInPeriod($other, 1, 21, '06 10:00');
    moment(21, AnalyticsStep::SignedUp, '06 10:20');

    // The second of the first version within a week of the start, a day after the period; the second of the other too late.
    expect(reachedIn($this->period, $goal))->toBe([1 => 2, 2 => 1])
        ->and(reachedIn($this->period, funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp], FunnelWindow::Month)))->toBe([1 => 2, 2 => 2])
        ->and(reachedIn($other, $goal))->toBe([1 => 1]);
});

it('counts a visitor once however often they play, and each version by its own plays', function () {
    $goal = funnelOf([FunnelStepType::GameStarted, FunnelStepType::PostOpened], FunnelWindow::Visit);
    $of = fn (int $visit): array => ['session_id' => $visit, 'visit_id' => $visit];

    // Twice on one assignment, each time on to a post.
    $assignment = playerInPeriod($this->period, 1, 1, '03 10:00');
    moment(1, AnalyticsStep::PostOpened, '03 10:05', $of(visitPlayedOn($assignment)));
    $again = playerInPeriod($this->period, 1, 1, '04 10:00', $assignment);
    moment(1, AnalyticsStep::PostOpened, '04 10:05', $of(visitPlayedOn($again)));

    // Two versions on one visit, the post before the second start.
    $first = playerInPeriod($this->period, 1, 2, '05 10:00');
    $visit = visitPlayedOn($first);
    moment(2, AnalyticsStep::PostOpened, '05 10:05', $of($visit));
    playerInPeriod($this->period, 2, 2, '05 10:10', visit: $visit);

    expect(reachedIn($this->period, $goal))->toBe([1 => 2]);
});

it('gives what a play brought to that play alone, though others were begun on its visit', function () {
    $finished = fn (int $visit): array => ['session_id' => $visit, 'visit_id' => $visit, 'subject' => $this->game->id];
    $goal = funnelOf([FunnelStepType::GameStarted, FunnelStepType::GameFinished], FunnelWindow::Visit);

    // As a guest to the end, then once more as the member they became, on the same visit and version: given it again as one.
    $members = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-02 09:00:00', '2026-11-20 09:00:00', GameAudience::Authenticated);
    $visit = visitPlayedOn(playerInPeriod($this->period, 1, 1, '03 10:01'));
    moment(1, AnalyticsStep::GameFinished, '03 10:05', $finished($visit));
    playerInPeriod($members, 1, 1, '03 10:10', visit: $visit);

    // To the end while one period ran, and once more in the next.
    $next = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-20 09:00:00');
    $visit = visitPlayedOn(playerInPeriod($this->period, 1, 2, '20 08:50'));
    moment(2, AnalyticsStep::GameFinished, '20 08:55', $finished($visit));
    playerInPeriod($next, 1, 2, '20 09:05', visit: $visit);

    expect(reachedIn($this->period, $goal))->toBe([1 => 2])
        ->and(reachedIn($members, $goal))->toBe([])
        ->and(reachedIn($next, $goal))->toBe([]);
});

it('gives what two plays were begun before to the later of them, whichever period it was of', function () {
    $goal = funnelOf([FunnelStepType::GameStarted, FunnelStepType::GameFinished], FunnelWindow::Visit);
    $next = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-20 09:00:00');

    // Left unfinished in one period, begun again in the next on the same visit, and only then finished.
    $visit = visitPlayedOn(playerInPeriod($this->period, 1, 1, '20 08:50'));
    playerInPeriod($next, 2, 1, '20 09:05', visit: $visit);
    moment(1, AnalyticsStep::GameFinished, '20 09:10', ['session_id' => $visit, 'visit_id' => $visit, 'subject' => $this->game->id]);

    expect(reachedIn($this->period, $goal))->toBe([])
        ->and(reachedIn($next, $goal))->toBe([2 => 1]);

    // Begun again days after the last play of the first period, still in the goal's time.
    playerInPeriod($this->period, 1, 2, '19 10:00');
    playerInPeriod($next, 1, 2, '22 10:00');
    moment(2, AnalyticsStep::SignedUp, '22 10:20');
    $goal = funnelOf([FunnelStepType::GameStarted, FunnelStepType::SignedUp]);

    expect(reachedIn($this->period, $goal))->toBe([])
        ->and(reachedIn($next, $goal))->toBe([1 => 1]);
});

it('counts a play whichever day its network files it under, and one begun after the period on its assignment', function () {
    $goal = funnelOf([FunnelStepType::GameStarted, FunnelStepType::SignedUp]);
    $period = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-15 06:00:00', '2026-11-17 23:50:00');

    // By a network behind UTC, the day before the period; by one ahead of it, the day after.
    foreach ([[1, '15 07:00', '2026-11-14'], [2, '17 23:10', '2026-11-18']] as $person => [$version, $started, $day]) {
        playerInPeriod($period, $version, $person + 1, $started);
        AnalyticsMoment::query()->where('person_key', $person + 1)->update(['day' => $day]);
        moment($person + 1, AnalyticsStep::SignedUp, '18 01:00');
    }

    // Went nowhere while it ran, came back on the same assignment days after.
    playerInPeriod($period, 1, 3, '26 10:00', playerInPeriod($period, 1, 3, '16 10:00'));
    moment(3, AnalyticsStep::SignedUp, '26 10:20');
    expect(reachedIn($period, $goal))->toBe([1 => 2, 2 => 1]);

    // Never more days than are read at a time, the period's first the first of them.
    config(['analytics.max_range_days' => 10]);
    expect(reachedIn($period, $goal))->toBe([1 => 1, 2 => 1]);
});

it('counts a running period up to today, each version alike by a goal of one, and nothing until the moments are read', function () {
    $running = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-25 09:00:00');

    foreach ([1, 2] as $version) {
        playerInPeriod($running, $version, $version, '30 10:00');
        moment($version, AnalyticsStep::SignedUp, '30 10:20');
    }

    expect(reachedIn($running, funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp])))->toBe([1 => 1, 2 => 1])
        ->and(reachedIn($running, funnelOf([FunnelStep::of(FunnelStepType::GameStarted, ['game' => $this->game->id, 'version' => $running->versions[1]->id]), FunnelStepType::SignedUp])))->toBe([1 => 1, 2 => 1]);

    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    expect(app(PeriodGoalQuery::class)->reached($running, funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp])->fromGame($this->game->id), CarbonImmutable::now()))->toBeNull();
});
