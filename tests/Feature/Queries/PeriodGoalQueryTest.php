<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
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

it('counts a running period up to today, a goal of one version by its players, and nothing until the moments are read', function () {
    $running = comparisonPeriod($this->game, [1 => 50, 2 => 50], '2026-11-25 09:00:00');

    foreach ([1, 2] as $version) {
        playerInPeriod($running, $version, $version, '30 10:00');
        moment($version, AnalyticsStep::SignedUp, '30 10:20');
    }

    expect(reachedIn($running, funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp])))->toBe([1 => 1, 2 => 1])
        ->and(reachedIn($running, funnelOf([FunnelStep::of(FunnelStepType::GameStarted, ['game' => $this->game->id, 'version' => $running->versions[1]->id]), FunnelStepType::SignedUp])))->toBe([2 => 1]);

    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();
    app()->forgetScopedInstances();
    expect(app(PeriodGoalQuery::class)->reached($running, funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp])->fromGame($this->game->id), CarbonImmutable::now()))->toBeNull();
});
