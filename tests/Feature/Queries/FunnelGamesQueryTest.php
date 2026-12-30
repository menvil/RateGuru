<?php

use App\Enums\AnalyticsStep;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Models\AnalyticsRollupState;
use App\Queries\Analytics\FunnelGamesQuery;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\PlaysInside;
use App\Support\Games\ContentSetDraftRules;
use Carbon\CarbonImmutable;

/*
 * A step of a funnel that starts a game, unfolded: its people, each in one
 * version of a game and as far as they got in it within the funnel's time —
 * and, over plays made up at random, as many at every round as a funnel with
 * that round for its next step.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    readMoments();
});

/** 1–10 November. */
function daysUnfolded(): AnalyticsPeriod
{
    return AnalyticsPeriod::read(null, '2026-11-01', '2026-11-10', CarbonImmutable::now(), 400, 93);
}

function unfolded(FunnelDefinition $funnel, int $step): PlaysInside
{
    return app(FunnelGamesQuery::class)->inside($funnel, daysUnfolded(), $step) ?? throw new RuntimeException('The moments are not read.');
}

/** A person starts a version of a game, answers so many of its rounds, a minute each, and sees the result or not. */
function playedInside(int $person, string $at, int $version, int $rounds, bool $result = false, int $game = 5, ?int $session = null): void
{
    $began = CarbonImmutable::parse('2026-11-'.$at, 'UTC');
    $of = ['subject' => $game, 'version_id' => $version, 'session_id' => $session];
    moment($person, AnalyticsStep::GameStarted, $began, $of);

    for ($round = 1; $round <= $rounds; $round++) {
        moment($person, AnalyticsStep::RoundAnswered, $began->addMinutes($round), [...$of, 'detail' => (string) $round]);
    }

    if ($result) {
        moment($person, AnalyticsStep::ResultSeen, $began->addMinutes($rounds), [...$of, 'detail' => 's3']);
    }
}

it('counts everyone of the step in one version, as far as they got in it', function () {
    foreach ([[5, true], [2, false], [0, false]] as $person => [$rounds, $result]) {
        moment($person + 1, AnalyticsStep::Arrived, '02 10:00');
        playedInside($person + 1, '02 10:01', 70, $rounds, $result);
    }

    // Two versions: the one they got further in; and as far in both, the first.
    playedInside(4, '03 10:00', 70, 1);
    playedInside(4, '03 11:00', 71, 3);
    playedInside(5, '03 10:00', 71, 2);
    playedInside(5, '03 11:00', 70, 2);
    // Before the period, and somebody who played nothing.
    playedInside(6, '11 10:00', 70, 5, true);
    moment(7, AnalyticsStep::Arrived, '02 10:00');

    $inside = unfolded(funnelOf([FunnelStepType::GameStarted, FunnelStepType::SignedUp]), 1);

    expect($inside->people())->toBe(5)
        ->and($inside->versions())->toBe([['game' => 5, 'version' => 70, 'people' => 3], ['game' => 5, 'version' => 71, 'people' => 2]])
        ->and($inside->reached(70, 5))->toBe(['started' => 3, 'marks' => [1 => 2, 2 => 2, 3 => 1, 4 => 1, 5 => 1], 'result' => 1])
        ->and($inside->reached(71, 3))->toBe(['started' => 2, 'marks' => [1 => 2, 2 => 2, 3 => 1], 'result' => 0])
        ->and($inside->reached(99, 2))->toBe(['started' => 0, 'marks' => [1 => 0, 2 => 0], 'result' => 0])
        ->and(PlaysInside::fromArray(json_decode((string) json_encode($inside->toArray()), true)))->toEqual($inside);
});

it('follows a play only from the step on, and for as long as the funnel gives', function () {
    // Started before landing: not the start this funnel counts.
    playedInside(1, '02 09:00', 70, 4, true);
    moment(1, AnalyticsStep::Arrived, '02 10:00');
    playedInside(1, '02 11:00', 70, 1);
    // Begun in the last minutes of the day the funnel gives: two rounds of it were in time.
    moment(2, AnalyticsStep::Arrived, '02 10:00');
    playedInside(2, '03 09:58', 70, 5, true);

    $inside = unfolded(funnelOf([FunnelStepType::Landed, FunnelStepType::GameStarted], FunnelWindow::Day), 2);

    expect($inside->reached(70, 5))->toBe(['started' => 2, 'marks' => [1 => 2, 2 => 1, 3 => 0, 4 => 0, 5 => 0], 'result' => 0]);
});

it('counts a round answered from the step on, not one before it, though a play begun earlier is gone on with', function () {
    $of = fn (string $round): array => ['subject' => 5, 'version_id' => 70, 'detail' => $round];
    // Two tabs: the first round of one play, another begun after landing, and the first one gone on with.
    moment(1, AnalyticsStep::GameStarted, '02 09:00', ['subject' => 5, 'version_id' => 70]);
    moment(1, AnalyticsStep::RoundAnswered, '02 09:01', $of('1'));
    moment(1, AnalyticsStep::Arrived, '02 09:02');
    moment(1, AnalyticsStep::GameStarted, '02 09:03', ['subject' => 5, 'version_id' => 70]);
    moment(1, AnalyticsStep::RoundAnswered, '02 09:04', $of('2'));
    moment(2, AnalyticsStep::Arrived, '02 10:00');
    playedInside(2, '02 10:01', 70, 2);
    $start = FunnelStep::of(FunnelStepType::GameStarted, ['game' => 5, 'version' => 70]);
    $round = fn (int $at): int => app(FunnelQuery::class)->figures(funnelOf([FunnelStepType::Landed, $start, FunnelStep::of(FunnelStepType::RoundReached, ['game' => 5, 'version' => 70, 'at' => $at])]), daysUnfolded())->people[2];

    $reached = unfolded(funnelOf([FunnelStepType::Landed, $start]), 2)->reached(70, 2);

    expect($reached)->toBe(['started' => 2, 'marks' => [1 => 1, 2 => 2], 'result' => 0])
        ->and($reached['marks'])->toBe([1 => $round(1), 2 => $round(2)]);
});

it('tells every round of the longest game a set can make', function () {
    $most = ContentSetDraftRules::MOST_ROUNDS;
    playedInside(1, '02 10:00', 70, $most, true);
    playedInside(2, '02 10:00', 70, 31);

    $reached = unfolded(funnelOf([FunnelStepType::GameStarted, FunnelStepType::SignedUp]), 1)->reached(70, $most);

    expect($reached)->toBe(['started' => 2, 'marks' => array_combine(range(1, $most), [...array_fill(0, 31, 2), ...array_fill(0, $most - 31, 1)]), 'result' => 1]);
});

it('follows a play of the same visit alone where the funnel is of one', function () {
    $here = ['session_id' => 40];
    moment(1, AnalyticsStep::Arrived, '02 10:00', $here);
    playedInside(1, '02 10:01', 70, 1, session: 40);
    // Gone on with in another visit.
    moment(1, AnalyticsStep::RoundAnswered, '02 14:00', ['subject' => 5, 'version_id' => 70, 'detail' => '2', 'session_id' => 41]);

    $inside = unfolded(funnelOf([FunnelStepType::Landed, FunnelStepType::GameStarted], FunnelWindow::Visit), 2);

    expect($inside->reached(70, 2))->toBe(['started' => 1, 'marks' => [1 => 1, 2 => 0], 'result' => 0]);
});

it('counts the game and the version a step is narrowed to alone', function () {
    playedInside(1, '02 10:00', 70, 3, game: 5);
    playedInside(1, '02 11:00', 80, 5, true, game: 6);
    playedInside(2, '02 10:00', 71, 1, game: 5);
    $of = fn (array $narrowed): array => unfolded(funnelOf([FunnelStep::of(FunnelStepType::GameStarted, $narrowed), FunnelStepType::SignedUp]), 1)->versions();

    expect($of([]))->toBe([['game' => 6, 'version' => 80, 'people' => 1], ['game' => 5, 'version' => 71, 'people' => 1]])
        ->and($of(['game' => 5]))->toBe([['game' => 5, 'version' => 71, 'people' => 1], ['game' => 5, 'version' => 70, 'people' => 1]])
        ->and($of(['game' => 5, 'version' => 70]))->toBe([['game' => 5, 'version' => 70, 'people' => 1]]);
});

it('counts as many at every round as a funnel with that round for its next step', function (FunnelOrder $order, FunnelWindow $window, int $seed) {
    mt_srand($seed);

    for ($person = 1; $person <= 60; $person++) {
        $at = CarbonImmutable::parse('2026-11-01', 'UTC')->addMinutes(mt_rand(0, 6 * 1440));

        for ($times = mt_rand(1, 4); $times > 0; $times--) {
            // A visit of its own every time, with what is done in it one after another.
            $session = $person * 10 + $times;
            $of = ['session_id' => $session];

            foreach ([AnalyticsStep::Arrived, 'play', AnalyticsStep::SignedUp] as $step) {
                $at = $at->addMinutes(mt_rand(0, 3));

                if (mt_rand(1, 10) > 7) {
                    continue;
                }

                if ($step === 'play') {
                    $rounds = mt_rand(0, 3);
                    playedInside($person, $at->format('d H:i'), mt_rand(70, 71), $rounds, $rounds === 3 && mt_rand(0, 1) === 1, session: $session);
                    $at = $at->addMinutes($rounds);
                } else {
                    moment($person, $step, $at, $of);
                }
            }

            $at = $at->addMinutes(mt_rand(60, 4000));
        }
    }

    $start = FunnelStep::of(FunnelStepType::GameStarted, ['game' => 5, 'version' => 70]);
    $funnel = funnelOf([FunnelStepType::Landed, $start, FunnelStepType::SignedUp], $window, $order);
    $reached = unfolded($funnel, 2)->reached(70, 3);
    $counted = fn (FunnelStep $next): int => app(FunnelQuery::class)->figures(funnelOf([FunnelStepType::Landed, $start, $next], $window, $order), daysUnfolded())->people[2];
    $any = funnelOf([FunnelStepType::Landed, FunnelStepType::GameStarted], $window, $order);

    expect($reached['started'])->toBe(app(FunnelQuery::class)->figures($funnel, daysUnfolded())->people[1])->toBeGreaterThan(5)
        ->and(unfolded($any, 2)->people())->toBe(app(FunnelQuery::class)->figures($any, daysUnfolded())->people[1])
        ->and($reached['result'])->toBe($counted(FunnelStep::of(FunnelStepType::ResultSeen, ['game' => 5, 'version' => 70])));

    foreach ([1, 2, 3] as $round) {
        expect($reached['marks'][$round])->toBe($counted(FunnelStep::of(FunnelStepType::RoundReached, ['game' => 5, 'version' => 70, 'at' => $round])));
    }
})->with([
    'in order, within a day' => [FunnelOrder::InOrder, FunnelWindow::Day],
    'in order, within a week' => [FunnelOrder::InOrder, FunnelWindow::Week],
    'in order, in one visit' => [FunnelOrder::InOrder, FunnelWindow::Visit],
])->with([11, 12, 13]);

it('counts everyone of the step in any order too', function () {
    // Played before landing: any order lets them.
    playedInside(1, '02 09:00', 70, 3, true);
    moment(1, AnalyticsStep::Arrived, '02 10:00');
    moment(2, AnalyticsStep::Arrived, '02 10:00');
    playedInside(2, '02 11:00', 71, 1);
    $funnel = funnelOf([FunnelStepType::Landed, FunnelStepType::GameStarted], FunnelWindow::Day, FunnelOrder::AnyOrder);
    $inside = unfolded($funnel, 2);

    expect($inside->people())->toBe(2)->toBe(app(FunnelQuery::class)->figures($funnel, daysUnfolded())->people[1])
        ->and($inside->reached(70, 3))->toBe(['started' => 1, 'marks' => [1 => 1, 2 => 1, 3 => 1], 'result' => 1])
        ->and($inside->reached(71, 3)['marks'])->toBe([1 => 1, 2 => 0, 3 => 0]);
});

it('reads nothing until the moments are read, and unfolds nothing but the start of a game', function () {
    $funnel = funnelOf([FunnelStepType::GameStarted, FunnelStepType::GameFinished]);
    AnalyticsRollupState::current()->forceFill(['moments_filled_at' => null])->save();

    expect(app(FunnelGamesQuery::class)->inside($funnel, daysUnfolded(), 1))->toBeNull()
        ->and(FunnelGamesQuery::canUnfold($funnel, 1))->toBeTrue()
        ->and(FunnelGamesQuery::canUnfold($funnel, 2))->toBeFalse()
        ->and(FunnelGamesQuery::canUnfold($funnel, 3))->toBeFalse()
        ->and(fn () => app(FunnelGamesQuery::class)->inside($funnel, daysUnfolded(), 2))->toThrow(InvalidArgumentException::class);
});
