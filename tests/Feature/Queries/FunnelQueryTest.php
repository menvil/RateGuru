<?php

use App\Enums\AnalyticsDimension;
use App\Enums\AnalyticsStep;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\AnalyticsVisit;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;

/*
 * A funnel counted from the moments of each step: who enters, each step after
 * the one before it and in time, a person once by their best attempt, those
 * who may still get there apart, coming back on another day, several posts,
 * any order, one visit — and, over journeys made up at random, the same
 * figures as a count made one person at a time.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    readMoments();
});

function funnelPeriod(string $from = '2026-11-01', string $to = '2026-11-10'): AnalyticsPeriod
{
    return AnalyticsPeriod::read(null, $from, $to, CarbonImmutable::now(), 400, 93);
}

function countFunnel(FunnelDefinition $funnel, ?AnalyticsPeriod $period = null): FunnelFigures
{
    return app(FunnelQuery::class)->figures($funnel, $period ?? funnelPeriod()) ?? throw new RuntimeException('The moments are not read.');
}

it('counts each person once, by the attempt that got furthest', function () {
    // Twice, the second time to the end.
    moment(1, AnalyticsStep::Arrived, '02 10:00');
    moment(1, AnalyticsStep::PostOpened, '02 10:05', ['subject' => 7]);
    moment(1, AnalyticsStep::Arrived, '05 10:00');
    moment(1, AnalyticsStep::PostOpened, '05 10:02', ['subject' => 8]);
    moment(1, AnalyticsStep::GuestVoted, '05 10:06', ['subject' => 8]);
    // The vote before the post opened.
    moment(2, AnalyticsStep::Arrived, '03 10:00');
    moment(2, AnalyticsStep::GuestVoted, '03 10:01', ['subject' => 7]);
    moment(2, AnalyticsStep::PostOpened, '03 10:03', ['subject' => 7]);
    // Only landed, and before the period.
    moment(3, AnalyticsStep::Arrived, '04 10:00');
    moment(4, AnalyticsStep::Arrived, '11 10:00');
    moment(4, AnalyticsStep::PostOpened, '11 10:00');

    $figures = countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], FunnelWindow::Day));

    expect($figures->people)->toBe([3, 2, 1])->and($figures->settled)->toBe([3, 2, 1])->and($figures->open)->toBe(0)
        ->and($figures->seconds)->toBe([null, 150, 240]);
});

it('counts a step within the time a funnel gives from its first, to the second', function () {
    moment(1, AnalyticsStep::Arrived, '02 10:00');
    moment(1, AnalyticsStep::SignedUp, '03 10:00');
    moment(2, AnalyticsStep::Arrived, '02 10:00');
    moment(2, AnalyticsStep::SignedUp, '03 10:01');

    expect(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp], FunnelWindow::Day))->people)->toBe([2, 1])
        ->and(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp], FunnelWindow::Week))->people)->toBe([2, 2]);
});

it('keeps those who may still get there out of the share, and says how many they are', function () {
    foreach (['20 10:00', '28 10:00', '29 10:00'] as $person => $at) {
        moment($person + 1, AnalyticsStep::Arrived, $at);
    }

    moment(1, AnalyticsStep::SignedUp, '21 10:00');
    moment(3, AnalyticsStep::SignedUp, '29 11:00');
    // One whose first attempt is over, and whose last is not.
    moment(4, AnalyticsStep::Arrived, '18 10:00');
    moment(4, AnalyticsStep::Arrived, '30 10:00');

    $figures = countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp]), funnelPeriod('2026-11-18', '2026-11-30'));

    expect($figures->people)->toBe([4, 2])->and($figures->settled)->toBe([2, 1])->and($figures->open)->toBe(2)
        ->and($figures->reached(1))->toBe(0.5)->and($figures->reached(1, 30))->toBeNull();
});

it('takes another moment for a step the same as the one before it', function () {
    moment(1, AnalyticsStep::PostOpened, '02 10:00', ['subject' => 7]);
    moment(2, AnalyticsStep::PostOpened, '02 10:00', ['subject' => 7]);
    moment(2, AnalyticsStep::PostOpened, '02 10:00', ['subject' => 8]);

    expect(countFunnel(funnelOf([FunnelStepType::PostOpened, FunnelStepType::PostOpened]))->people)->toBe([2, 1])
        ->and(countFunnel(funnelOf([FunnelStepType::PostOpened, FunnelStep::of(FunnelStepType::PostOpened, ['post' => 8])]))->people)->toBe([2, 1]);
});

it('takes the steps of one second in the order of the funnel', function () {
    moment(1, AnalyticsStep::GameStarted, '02 10:00', ['subject' => 3]);
    moment(1, AnalyticsStep::GameSeen, '02 10:00', ['subject' => 3]);

    expect(countFunnel(funnelOf([FunnelStepType::GameSeen, FunnelStepType::GameStarted]))->people)->toBe([1, 1]);
});

it('counts coming back by the days after the step before it', function (array $refinement, array $back) {
    foreach (['02 23:50', '03 00:10', '04 10:00', '09 10:00'] as $person => $at) {
        moment($person, AnalyticsStep::SignedUp, '02 10:00');
        moment($person, AnalyticsStep::Arrived, '02 10:00');
        moment($person, AnalyticsStep::Arrived, $at);
    }

    $figures = app(FunnelQuery::class)->people(funnelOf([FunnelStepType::SignedUp, FunnelStep::of(FunnelStepType::CameBack, $refinement)], FunnelWindow::Month), funnelPeriod());

    expect($figures->where('c.depth', 2)->orderBy('c.person_key')->pluck('person_key')->all())->toBe($back);
})->with([
    'any later day' => [[], [1, 2, 3]],
    'the next day' => [['from_day' => 1, 'to_day' => 1], [1]],
    'within three days' => [['to_day' => 3], [1, 2]],
    'on day two' => [['from_day' => 2, 'to_day' => 2], [2]],
    'not before day three' => [['from_day' => 3], [3]],
]);

it('takes no later attempt at a step for the one a return came too late after', function () {
    // Opened a post on the 2nd and the 6th, and was back the day after the 6th alone: nobody's next day.
    moment(1, AnalyticsStep::Arrived, '02 10:00');
    moment(1, AnalyticsStep::PostOpened, '02 10:05');
    moment(1, AnalyticsStep::PostOpened, '06 10:00');
    moment(1, AnalyticsStep::Arrived, '07 09:00');
    moment(2, AnalyticsStep::SignedUp, '02 10:00');

    foreach (['03', '06', '07'] as $day) {
        moment(2, AnalyticsStep::Arrived, $day.' 10:00');
    }

    $nextDay = FunnelStep::of(FunnelStepType::CameBack, ['from_day' => 1, 'to_day' => 1]);

    expect(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, $nextDay]), funnelPeriod('2026-11-02', '2026-11-02'))->people)->toBe([1, 1, 0])
        ->and(countFunnel(funnelOf([FunnelStepType::SignedUp, FunnelStepType::CameBack, $nextDay]))->people)->toBe([1, 1, 0]);
});

it('counts a return no visit was recorded of, and not a visit the session only went on with', function () {
    $visit = fn (string $visitor): int => analyticsVisit($visitor)->id;
    [$first, $second] = [$visit('ann'), $visit('ann')];

    foreach ([1, 2, 3] as $person) {
        moment($person, AnalyticsStep::SignedUp, '02 23:50', ['session_id' => $first]);
    }

    // A paid click held the browser; past midnight on another page; a visit of its own.
    moment(1, AnalyticsStep::CameBack, '03 10:00');
    moment(2, AnalyticsStep::Arrived, '03 00:05', ['visit_id' => $second, 'session_id' => $first]);
    moment(3, AnalyticsStep::Arrived, '03 00:55', ['visit_id' => $second, 'session_id' => $second]);

    $back = app(FunnelQuery::class)->people(funnelOf([FunnelStepType::SignedUp, FunnelStepType::CameBack]), funnelPeriod());

    expect($back->where('c.depth', 2)->orderBy('c.person_key')->pluck('person_key')->all())->toBe([1, 3])
        ->and(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp]))->people)->toBe([2, 0]);
});

it('tells another day by the clock, whatever day a paid click counts on', function () {
    moment(1, AnalyticsStep::Arrived, '03 01:00');
    // The day of its network is not over yet.
    moment(1, AnalyticsStep::Arrived, '03 05:00', ['day' => '2026-11-02']);
    moment(2, AnalyticsStep::Arrived, '03 01:00', ['day' => '2026-11-02']);
    moment(2, AnalyticsStep::Arrived, '04 01:00', ['day' => '2026-11-03']);

    expect(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::CameBack]))->people)->toBe([2, 1]);
});

it('goes on from the day they came back', function () {
    moment(1, AnalyticsStep::SignedUp, '02 10:00');
    moment(1, AnalyticsStep::PostVoted, '02 11:00');
    moment(1, AnalyticsStep::Arrived, '03 10:00');
    moment(2, AnalyticsStep::SignedUp, '02 10:00');
    moment(2, AnalyticsStep::Arrived, '03 10:00');
    moment(2, AnalyticsStep::PostVoted, '03 11:00');

    expect(countFunnel(funnelOf([FunnelStepType::SignedUp, FunnelStepType::CameBack, FunnelStepType::Voted]))->people)->toBe([2, 2, 1]);
});

it('counts votes on several posts at the last of them, each post once', function () {
    foreach ([1 => [7, 8, 9], 2 => [7, 7, 8], 3 => [7, 8]] as $person => $posts) {
        moment($person, AnalyticsStep::Arrived, '02 10:00');

        foreach ($posts as $minute => $post) {
            moment($person, $minute === 1 ? AnalyticsStep::PostRated : AnalyticsStep::PostVoted, '02 10:0'.($minute + 1), ['subject' => $post]);
        }
    }

    moment(1, AnalyticsStep::Commented, '02 10:04');
    moment(2, AnalyticsStep::Commented, '02 10:04');
    $three = FunnelStep::of(FunnelStepType::Voted, ['times' => 3]);

    $figures = countFunnel(funnelOf([FunnelStepType::Landed, $three, FunnelStepType::Commented]));

    expect($figures->people)->toBe([3, 1, 1])->and($figures->seconds)->toBe([null, 180, 60])
        ->and(countFunnel(funnelOf([FunnelStepType::Landed, $three, FunnelStepType::Commented], order: FunnelOrder::AnyOrder))->people)->toBe([3, 1, 1]);
});

it('counts a post voted on before the period at that vote, whatever period is asked for', function () {
    moment(1, AnalyticsStep::GuestVoted, '01 10:00', ['subject' => 7]);
    moment(1, AnalyticsStep::Arrived, '05 10:00');

    foreach ([7, 8, 9] as $minute => $post) {
        moment(1, AnalyticsStep::PostVoted, "05 10:0{$minute}", ['subject' => $post]);
    }

    $of = fn (int $times, string $from): array => countFunnel(funnelOf([FunnelStepType::Landed, FunnelStep::of(FunnelStepType::Voted, ['times' => $times])], FunnelWindow::Day), funnelPeriod($from, '2026-11-05'))->people;

    expect($of(3, '2026-11-01'))->toBe([1, 0])->and($of(3, '2026-11-05'))->toBe([1, 0])->and($of(2, '2026-11-05'))->toBe([1, 1]);
});

it('counts steps in any order done within the time of each other', function () {
    // Commented first, then voted, and landed last.
    moment(1, AnalyticsStep::Commented, '01 23:00');
    moment(1, AnalyticsStep::PostVoted, '02 10:00');
    moment(1, AnalyticsStep::Arrived, '02 11:00');
    // Too far apart.
    moment(2, AnalyticsStep::Commented, '02 10:00');
    moment(2, AnalyticsStep::Arrived, '02 20:00');
    moment(2, AnalyticsStep::PostVoted, '03 10:01');
    // The last without the one before it.
    moment(3, AnalyticsStep::Arrived, '02 10:00');
    moment(3, AnalyticsStep::Commented, '02 10:05');

    $figures = countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted, FunnelStepType::Commented], FunnelWindow::Day, FunnelOrder::AnyOrder));

    expect($figures->people)->toBe([3, 2, 1])->and($figures->seconds)->toBe([null, null, null]);
});

it('counts one visit by its session, however long it is', function () {
    moment(1, AnalyticsStep::Arrived, '02 10:00', ['session_id' => 5]);
    moment(1, AnalyticsStep::GuestVoted, '02 15:00', ['session_id' => 5]);
    moment(2, AnalyticsStep::Arrived, '02 10:00', ['session_id' => 6]);
    moment(2, AnalyticsStep::GuestVoted, '02 10:05', ['session_id' => 7]);
    moment(3, AnalyticsStep::Arrived, '02 10:00');
    moment(3, AnalyticsStep::GuestVoted, '02 10:05');

    foreach (FunnelOrder::cases() as $order) {
        expect(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], FunnelWindow::Visit, $order))->people)->toBe([2, 1]);
    }
});

it('takes a visit for over once nothing was done in it for as long as ends a session', function () {
    foreach ([1 => '11:58', 2 => '11:25'] as $person => $last) {
        moment($person, AnalyticsStep::Arrived, '30 11:00', ['session_id' => $person]);
        moment($person, AnalyticsStep::PostOpened, "30 {$last}", ['session_id' => $person]);
    }

    foreach (FunnelOrder::cases() as $order) {
        $figures = countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted], FunnelWindow::Visit, $order), funnelPeriod('2026-11-30', '2026-11-30'));

        expect($figures->people)->toBe([2, 2, 0])->and($figures->settled)->toBe([1, 1, 0])->and($figures->open)->toBe(1);
    }
});

it('counts the longest funnel there can be, on every engine', function (FunnelOrder $order, FunnelWindow $window) {
    // Six posts voted on, one a minute: every step but the first is of several, each more than the one before.
    moment(1, AnalyticsStep::GameStarted, '02 10:00', ['session_id' => 1]);
    moment(2, AnalyticsStep::GameStarted, '02 10:00', ['session_id' => 2]);

    foreach (range(1, 6) as $post) {
        moment(1, AnalyticsStep::PostVoted, '02 10:0'.$post, ['subject' => $post, 'session_id' => 1]);
        moment(2, AnalyticsStep::PostVoted, '02 10:0'.$post, ['subject' => min($post, 4), 'session_id' => 2]);
    }

    $votes = array_map(fn (int $times): FunnelStep => FunnelStep::of(FunnelStepType::Voted, ['times' => $times]), range(2, 6));
    $figures = countFunnel(funnelOf([FunnelStepType::GameStarted, ...$votes], $window, $order));

    // One vote is of one step where they are in order: the second needs two votes more than the first took.
    expect($figures->people)->toBe($order === FunnelOrder::InOrder ? [2, 2, 1, 0, 0, 0] : [2, 2, 2, 2, 1, 1]);
})->with([FunnelOrder::InOrder, FunnelOrder::AnyOrder])->with([FunnelWindow::Visit, FunnelWindow::Week]);

it('gives a moment of one second to the step fewer others can be', function (array $posts) {
    moment(1, AnalyticsStep::Arrived, '02 10:00');

    foreach ($posts as $post) {
        moment(1, AnalyticsStep::PostOpened, '02 10:01', ['subject' => $post]);
    }

    expect(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStep::of(FunnelStepType::PostOpened, ['post' => 8])]))->people)->toBe([1, 1, 1]);
})->with(['recorded one way' => [[7, 8]], 'and the other' => [[8, 7]]]);

it('tells a game played again of the play before the one that begins with it', function () {
    $of = ['subject' => 3];
    // Played before the days counted, and again in them, in the very second it was asked for.
    moment(1, AnalyticsStep::GameStarted, '01 10:00', $of);
    moment(1, AnalyticsStep::GameReplayed, '02 10:00', $of);
    moment(1, AnalyticsStep::GameStarted, '02 10:00', $of);
    // Both in them.
    moment(2, AnalyticsStep::GameStarted, '02 09:50', $of);
    moment(2, AnalyticsStep::GameStarted, '02 10:00', $of);
    moment(2, AnalyticsStep::GameReplayed, '02 10:00', $of);
    $funnel = funnelOf([FunnelStepType::GameStarted, FunnelStep::of(FunnelStepType::AfterResult, ['did' => 'replay'])]);

    expect(countFunnel($funnel, funnelPeriod('2026-11-02'))->people)->toBe([2, 1])
        ->and(countFunnel($funnel)->people)->toBe([2, 2]);
});

it('keeps what came before a game played again before it, though all of it was in one second', function (FunnelWindow $window) {
    $of = ['subject' => 3, 'session_id' => 7];
    // Finished, asked for again and begun again at once, however the three were recorded.
    foreach ([[AnalyticsStep::GameFinished, AnalyticsStep::GameReplayed, AnalyticsStep::GameStarted], [AnalyticsStep::GameStarted, AnalyticsStep::GameReplayed, AnalyticsStep::GameFinished]] as $person => $recorded) {
        moment($person + 1, AnalyticsStep::GameStarted, '02 10:00', $of);
        array_map(fn (AnalyticsStep $step) => moment($person + 1, $step, '02 10:05', $of), $recorded);
    }
    // A start and a finish of one second, with nothing played again in it, stand in the order of the funnel.
    moment(3, AnalyticsStep::GameStarted, '02 10:00', $of);
    moment(3, AnalyticsStep::GameFinished, '02 10:00', $of);
    // The second play alone: neither the finish nor the replay is of it.
    moment(4, AnalyticsStep::GameStarted, '01 10:00', $of);
    array_map(fn (AnalyticsStep $step) => moment(4, $step, '02 10:05', $of), [AnalyticsStep::GameFinished, AnalyticsStep::GameReplayed, AnalyticsStep::GameStarted]);
    $funnel = funnelOf([FunnelStepType::GameStarted, FunnelStepType::GameFinished, FunnelStep::of(FunnelStepType::AfterResult, ['did' => 'replay'])], $window);

    expect(countFunnel($funnel, funnelPeriod('2026-11-02'))->people)->toBe([4, 3, 2]);
})->with([FunnelWindow::Week, FunnelWindow::Visit]);

it('narrows a step to what it is saved with', function (FunnelStepType $type, array $refinement, array $moment, array $other) {
    [$step, $attributes] = $moment;
    [$otherStep, $otherAttributes] = $other;
    moment(1, AnalyticsStep::SignedUp, '02 10:00');
    moment(1, $step, '02 10:05', $attributes);
    moment(2, AnalyticsStep::SignedUp, '02 10:00');
    moment(2, $otherStep, '02 10:05', $otherAttributes);

    expect(countFunnel(funnelOf([FunnelStepType::SignedUp, FunnelStep::of($type, $refinement)]))->people)->toBe([2, 1]);
})->with([
    'a post' => [FunnelStepType::PostOpened, ['post' => 7], [AnalyticsStep::PostOpened, ['subject' => 7]], [AnalyticsStep::PostOpened, ['subject' => 8]]],
    'a rating' => [FunnelStepType::Voted, ['rating' => true], [AnalyticsStep::GuestRated, ['subject' => 7]], [AnalyticsStep::PostVoted, ['subject' => 7]]],
    'what opened the dialog' => [FunnelStepType::AuthOpened, ['trigger' => 'vote'], [AnalyticsStep::AuthOpened, ['detail' => 'vote']], [AnalyticsStep::AuthOpened, ['detail' => 'upload']]],
    'a medal of a level or higher' => [FunnelStepType::MedalEarned, ['medal' => 4, 'level' => 2], [AnalyticsStep::MedalEarned, ['subject' => 4, 'detail' => '3']], [AnalyticsStep::MedalEarned, ['subject' => 4, 'detail' => '1']]],
    'days in a row' => [FunnelStepType::StreakKept, ['days' => 7], [AnalyticsStep::StreakReached, ['subject' => 7]], [AnalyticsStep::StreakReached, ['subject' => 6]]],
    'a game' => [FunnelStepType::GameStarted, ['game' => 3], [AnalyticsStep::GameStarted, ['subject' => 3]], [AnalyticsStep::GameStarted, ['subject' => 4]]],
    'a version' => [FunnelStepType::GameStarted, ['game' => 3, 'version' => 11], [AnalyticsStep::GameStarted, ['subject' => 3, 'version_id' => 11]], [AnalyticsStep::GameStarted, ['subject' => 3, 'version_id' => 12]]],
    'a round' => [FunnelStepType::RoundReached, ['game' => 3, 'at' => 2], [AnalyticsStep::RoundAnswered, ['subject' => 3, 'detail' => '2']], [AnalyticsStep::RoundAnswered, ['subject' => 3, 'detail' => '1']]],
    'a duel won' => [FunnelStepType::DuelReached, ['at' => 3, 'won' => true], [AnalyticsStep::DuelFinished, ['subject' => 3, 'detail' => '3:won']], [AnalyticsStep::DuelFinished, ['subject' => 3, 'detail' => '3:lost']]],
    'a duel however it ended' => [FunnelStepType::DuelReached, ['at' => 3], [AnalyticsStep::DuelFinished, ['subject' => 3, 'detail' => '3:lost']], [AnalyticsStep::DuelFinished, ['subject' => 3, 'detail' => '2:won']]],
    'a step of the flow' => [FunnelStepType::FlowStep, ['game' => 3, 'key' => 'share-2'], [AnalyticsStep::FlowStepSeen, ['subject' => 3, 'detail' => 'share-2']], [AnalyticsStep::FlowStepSeen, ['subject' => 3, 'detail' => 'share']]],
    'what was done after a result' => [FunnelStepType::AfterResult, ['did' => 'feed'], [AnalyticsStep::GameLeft, ['subject' => 3, 'detail' => 'feed']], [AnalyticsStep::GameLeft, ['subject' => 3, 'detail' => 'post']]],
    'anything done after a result' => [FunnelStepType::AfterResult, [], [AnalyticsStep::GameReplayed, ['subject' => 3]], [AnalyticsStep::GameFinished, ['subject' => 3]]],
]);

it('lets in those whose first step was on a visit of the audience, whatever visit the rest was done on', function (array $audience, array $in) {
    $visits = [
        1 => analyticsVisit('ann', ['network_day' => '2026-11-02', 'source_key' => 'google:organic', 'country' => 'DE', 'device' => 'mobile', 'landing_key' => 'feed']),
        2 => analyticsVisit('bob', ['network_day' => '2026-11-02', 'source_key' => 'paid:3', 'campaign_key' => 'paid:31', 'country' => 'US', 'device' => 'desktop', 'landing_key' => 'posts.show', 'landing_post_id' => 7]),
        3 => analyticsVisit('cid', ['network_day' => '2026-11-02', 'source_key' => 'direct', 'landing_key' => 'games.play:3:11']),
        4 => analyticsVisit('dan', ['network_day' => '2026-11-02', 'source_key' => 'direct', 'landing_key' => 'games.play:30:11']),
        5 => analyticsVisit('eve', ['network_day' => '2026-11-02', 'source_key' => 'direct', 'landing_key' => 'profile.show']),
        // A click on a game nobody has any more: its page, of no game.
        6 => analyticsVisit('fay', ['network_day' => '2026-11-02', 'source_key' => 'direct', 'landing_key' => 'games.play']),
    ];
    fillAnalyticsRollup();
    AnalyticsVisit::query()->whereKey($visits[2]->id)->update(['known' => true]);

    foreach ($visits as $person => $visit) {
        moment($person, AnalyticsStep::Arrived, '02 10:00', ['visit_id' => $visit->id]);
        moment($person, AnalyticsStep::GuestVoted, '03 10:05');
    }

    $people = app(FunnelQuery::class)->people(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted], audience: $audience), funnelPeriod());

    expect($people->where('c.depth', 2)->orderBy('c.person_key')->pluck('person_key')->all())->toBe($in);
})->with([
    'everyone' => [[], [1, 2, 3, 4, 5, 6]],
    'paid' => [['traffic' => 'paid'], [2]],
    'unpaid' => [['traffic' => 'unpaid'], [1, 3, 4, 5, 6]],
    'a source' => [['source' => 'google:organic'], [1]],
    'a campaign' => [['campaign' => 'paid:31'], [2]],
    'a device' => [['device' => 'desktop'], [2]],
    'a country' => [['country' => 'DE'], [1]],
    'new people' => [['new_only' => true], [1, 3, 4, 5, 6]],
    'landed on the feed' => [['landing' => 'feed'], [1]],
    'landed on a post' => [['landing' => 'post', 'landing_id' => 7], [2]],
    'landed on another post' => [['landing' => 'post', 'landing_id' => 8], []],
    'landed on a game' => [['landing' => 'game', 'landing_id' => 3], [3]],
    'landed on any game' => [['landing' => 'game'], [3, 4, 6]],
    'landed elsewhere' => [['landing' => 'other'], [5]],
    'several at once' => [['traffic' => 'unpaid', 'country' => 'DE'], [1]],
]);

it('counts each source of the visit the first step was on, the most people first', function () {
    $google = analyticsVisit('ann', ['network_day' => '2026-11-02', 'source_key' => 'google:organic']);
    $direct = analyticsVisit('bob', ['network_day' => '2026-11-02', 'source_key' => 'direct']);
    fillAnalyticsRollup();

    foreach ([1 => $google, 2 => $google, 3 => $direct] as $person => $visit) {
        moment($person, AnalyticsStep::Arrived, '02 10:00', ['visit_id' => $visit->id]);
    }

    moment(1, AnalyticsStep::SignedUp, '02 10:05');
    moment(4, AnalyticsStep::Arrived, '29 10:00', ['visit_id' => $direct->id]);
    // Twice, on a visit of each: counted by the one that got further.
    moment(5, AnalyticsStep::Arrived, '02 10:00', ['visit_id' => $direct->id]);
    moment(5, AnalyticsStep::Arrived, '20 10:00', ['visit_id' => $google->id]);
    moment(5, AnalyticsStep::SignedUp, '20 10:05');

    $rows = app(FunnelQuery::class)->by(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp]), funnelPeriod('2026-11-01', '2026-11-30'), AnalyticsDimension::Source, 10);

    expect(array_map(fn (array $row): array => [$row['values']['source_key'], $row['figures']->people, $row['figures']->settled, $row['figures']->open], $rows))
        ->toBe([['google:organic', [3, 2], [3, 2], 0], ['direct', [2, 0], [1, 0], 1]])
        ->and(app(FunnelQuery::class)->by(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp]), funnelPeriod('2026-11-01', '2026-11-30'), AnalyticsDimension::Source, 1))->toHaveCount(1);
});

it('counts each campaign and banner the first step’s paid click was of, whatever the funnel’s own traffic', function (array $audience) {
    $visits = [
        1 => analyticsVisit('ann', ['network_day' => '2026-11-02', 'source_key' => 'paid:3', 'campaign_key' => 'paid:31']),
        2 => analyticsVisit('bob', ['network_day' => '2026-11-02', 'source_key' => 'paid:3', 'campaign_key' => 'paid:31']),
        3 => analyticsVisit('cid', ['network_day' => '2026-11-02', 'source_key' => 'paid:3', 'campaign_key' => 'paid:32']),
        // A banner has no campaign.
        4 => analyticsVisit('dan', ['network_day' => '2026-11-02', 'source_key' => 'paid:4']),
        5 => analyticsVisit('eve', ['network_day' => '2026-11-02', 'source_key' => 'direct']),
        // A link's own tag is no campaign bought here.
        6 => analyticsVisit('fay', ['network_day' => '2026-11-02', 'source_key' => 'google:organic', 'campaign_key' => 'tag:spring']),
    ];
    fillAnalyticsRollup();
    readMoments();

    foreach ($visits as $person => $visit) {
        moment($person, AnalyticsStep::Arrived, '02 10:00', ['visit_id' => $visit->id, 'session_id' => $visit->id]);

        if ($person !== 2) {
            moment($person, AnalyticsStep::SignedUp, '02 11:00');
        }
    }

    $rows = app(FunnelQuery::class)->byPaidCampaign(funnelOf([FunnelStepType::Landed, FunnelStepType::SignedUp], audience: $audience), funnelPeriod());

    expect(collect($rows)->mapWithKeys(fn (array $row): array => [$row['source'].' '.($row['campaign'] ?? '—') => $row['figures']->people])->sortKeys()->all())
        ->toBe(['3 31' => [2, 1], '3 32' => [1, 1], '4 —' => [1, 1]]);
})->with(['any' => [[]], 'paid' => [['traffic' => 'paid']], 'unpaid' => [['traffic' => 'unpaid']]]);

it('settles a tie of a split by its values, the one without last', function () {
    foreach ([1 => null, 2 => 'US', 3 => 'DE'] as $person => $country) {
        moment($person, AnalyticsStep::Arrived, '02 10:00', ['visit_id' => analyticsVisit("visitor-{$person}", ['network_day' => '2026-11-02', 'country' => $country])->id]);
    }

    fillAnalyticsRollup();

    expect(array_column(array_column(app(FunnelQuery::class)->by(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted]), funnelPeriod(), AnalyticsDimension::Country, 10), 'values'), 'country'))->toBe(['DE', 'US', null]);
});

it('is nothing until the moments are of every day, and none of a period nobody came in', function () {
    expect(countFunnel(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted])))->people->toBe([0, 0]);

    AnalyticsRollupState::query()->update(['moments_filled_at' => null]);
    app()->forgetScopedInstances();

    expect(app(FunnelQuery::class)->figures(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted]), funnelPeriod()))->toBeNull()
        ->and(app(FunnelQuery::class)->by(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted]), funnelPeriod(), AnalyticsDimension::Source, 10))->toBe([])
        ->and(app(FunnelQuery::class)->byPaidCampaign(funnelOf([FunnelStepType::Landed, FunnelStepType::Voted]), funnelPeriod()))->toBeNull();
});

/**
 * The same figures counted one person at a time: every start followed on by
 * the next moment of each step, or — in any order — every moment taken as the
 * beginning of the time and what was done in it looked at.
 *
 * @param  array<int, list<AnalyticsMoment>>  $journeys  each person's, all that is kept of them
 */
function countedByHand(FunnelDefinition $funnel, AnalyticsPeriod $period, array $journeys): FunnelFigures
{
    $steps = count($funnel->steps);
    $time = $funnel->window->days() === null ? null : $funnel->window->days() * 86400;
    $over = $period->now->getTimestamp() - ($time ?? 1800);
    $is = fn (AnalyticsMoment $moment, int $step): bool => collect($funnel->steps[$step]->conditions())->contains(
        fn (array $condition): bool => collect($condition)->every(fn (array $values, string $column): bool => in_array((string) $moment->getRawOriginal($column), array_map(strval(...), $values), true)),
    ) && ($funnel->steps[$step]->type !== FunnelStepType::CameBack || $moment->step !== AnalyticsStep::Arrived || $moment->visit_id === null || $moment->visit_id === $moment->session_id);
    $starts = fn (AnalyticsMoment $moment): bool => $is($moment, 0) && $moment->day >= $period->fromDay && $moment->day <= $period->toDay
        && ($period->arrivedBefore === null || $moment->happened_at < $period->arrivedBefore->getTimestamp());
    $day = fn (AnalyticsMoment $moment): int => intdiv($moment->happened_at, 86400);
    $people = $settled = array_fill(0, $steps, 0);
    $gaps = array_fill(0, $steps, []);
    $waiting = array_fill(0, $steps, 0);

    // Within one visit each session is a journey of its own, of the same person.
    foreach ($journeys as $of) {
        $attempts = [];
        $still = false;

        foreach ($time === null ? collect($of)->whereNotNull('session_id')->groupBy('session_id')->map->all()->all() : [$of] as $journey) {
            $ofSteps = fn (AnalyticsMoment $moment): array => array_values(array_filter(range(0, $steps - 1), fn (int $step): bool => $step === 0 ? $starts($moment) : $is($moment, $step)));
            $journey = array_filter($journey, fn (AnalyticsMoment $moment): bool => $ofSteps($moment) !== []);
            // Of one second: the step the funnel has first, then the one that can be fewer of the later, then the one recorded first.
            usort($journey, fn (AnalyticsMoment $one, AnalyticsMoment $other): int => [$one->happened_at, min($ofSteps($one)), max($ofSteps($one)), $one->id] <=> [$other->happened_at, min($ofSteps($other)), max($ofSteps($other)), $other->id]);
            $last = $journey === [] ? 0 : $journey[count($journey) - 1]->happened_at;
            // The places each step can be counted at: of several posts, the first vote ever on each.
            $places = array_map(function (int $step) use ($funnel, $journey, $is, $starts): array {
                $own = array_filter($journey, fn (AnalyticsMoment $moment): bool => $step === 0 ? $starts($moment) : $is($moment, $step));

                return $funnel->steps[$step]->times() === 1 ? array_keys($own) : array_values(collect($own)->map(fn (AnalyticsMoment $moment, int $place): array => [$moment->happened_at, $moment->id, $place, $moment->subject])->sort()->unique(3)->pluck(2)->sort()->all());
            }, range(0, $steps - 1));

            foreach ($journey as $at => $from) {
                $begun = $from->happened_at;
                $inTime = fn (int $place): bool => $time === null || $journey[$place]->happened_at <= $begun + $time;

                if ($funnel->order === FunnelOrder::AnyOrder) {
                    $of1 = array_values(array_filter($places[0], fn (int $place): bool => $journey[$place]->happened_at >= $begun && $inTime($place)));
                    $depth = $of1 === [] ? 0 : 1;

                    while ($depth > 0 && $depth < $steps) {
                        $within = array_values(array_filter($places[$depth], fn (int $place): bool => $journey[$place]->happened_at >= $begun && $inTime($place)));

                        if (count($within) < $funnel->steps[$depth]->times()) {
                            break;
                        }

                        $depth++;
                    }

                    if ($depth > 0) {
                        $attempts[] = [$depth, $journey[$of1[0]]->happened_at, [], ($time === null ? $last : $journey[$of1[0]]->happened_at)];
                    }

                    continue;
                }

                if (! $starts($from)) {
                    continue;
                }

                $times = [$begun];

                for ($step = 1; $step < $steps; $step++) {
                    $return = $funnel->steps[$step]->returnDays();
                    $next = array_values(array_filter($places[$step], fn (int $place): bool => $return === null ? $place > $at : $day($journey[$place]) >= $day($journey[$at]) + $return[0]));
                    $place = $next[$funnel->steps[$step]->times() - 1] ?? null;

                    // The first day they came back is the one that counts.
                    if ($place === null || ! $inTime($place) || ($return !== null && $return[1] !== null && $day($journey[$place]) > $day($journey[$at]) + $return[1])) {
                        break;
                    }

                    $at = $place;
                    $times[] = $journey[$at]->happened_at;
                }

                $attempts[] = [count($times), $begun, $times, $time === null ? $last : $begun];
            }

            $still = $still || collect($journey)->contains(fn (AnalyticsMoment $moment): bool => $starts($moment) && ($time === null ? $last : $moment->happened_at) > $over);
        }

        if ($attempts === []) {
            continue;
        }

        usort($attempts, fn (array $one, array $other): int => [$other[0], $one[1]] <=> [$one[0], $other[1]]);
        $best = $attempts[0];
        $done = max([0, ...array_column(array_filter($attempts, fn (array $attempt): bool => $attempt[3] <= $over), 0)]);

        for ($step = 0; $step < $steps; $step++) {
            $people[$step] += (int) ($best[0] > $step);
            $settled[$step] += (int) ($done > $step);

            if ($step > 0 && isset($best[2][$step])) {
                $gaps[$step][] = $best[2][$step] - $best[2][$step - 1];
            }
        }

        for ($step = 0; $step < $steps; $step++) {
            $waiting[$step] += (int) ($best[0] <= $step && $still);
        }
    }

    return new FunnelFigures($people, $settled, $waiting[$steps - 1], [null, ...array_map(fn (array $of): ?int => $of === [] ? null : (int) round((float) collect($of)->median()), array_slice($gaps, 1))], $waiting);
}

it('gives the figures of a count made one person at a time, over journeys made up at random', function (int $seed) {
    mt_srand($seed);
    $steps = [AnalyticsStep::Arrived, AnalyticsStep::Arrived, AnalyticsStep::CameBack, AnalyticsStep::PostOpened, AnalyticsStep::PostOpened, AnalyticsStep::GuestVoted, AnalyticsStep::PostVoted, AnalyticsStep::PostRated, AnalyticsStep::SignedUp, AnalyticsStep::Commented];
    // Half of them close together, where one attempt runs into the next; half until the moment of the count.
    [$first, $days, $most] = [['2026-11-05', 25, 9], ['2026-11-07', 6, 14], ['2026-11-25', 5, 12]][$seed % 3];
    $visits = array_map(fn (int $day): int => analyticsVisit("visitor-{$day}")->id, range(1, 31));
    $rows = [];

    foreach (range(1, 60) as $person) {
        foreach (range(1, mt_rand(1, $most)) as $ignored) {
            // Few seconds, so many happen at once, and few days, so times end between them.
            $at = CarbonImmutable::parse($first, 'UTC')->addDays(mt_rand(0, $days))->addHours([0, 11, 23][mt_rand(0, 2)])->addSeconds(mt_rand(0, 5) * 600);
            $session = $visits[(int) $at->format('d') - 1];
            $rows[] = [
                'person_key' => $person, 'step' => $steps[mt_rand(0, count($steps) - 1)]->value, 'subject' => mt_rand(1, 3), 'detail' => '', 'happened_at' => $at->getTimestamp(),
                // The day it counts on may be the one before (a paid click's network day), and a visit may go on with a session begun earlier.
                'day' => $at->subDays(mt_rand(0, 5) === 0 ? 1 : 0)->toDateString(),
                'session_id' => mt_rand(0, 4) === 0 ? null : $session, 'visit_id' => [null, $session, $visits[30]][mt_rand(0, 2)],
            ];
        }
    }

    AnalyticsMoment::query()->insert($rows);
    $journeys = AnalyticsMoment::query()->orderBy('id')->get()->groupBy('person_key')->map(fn ($of) => array_values($of->all()))->all();
    $any = [
        FunnelStepType::Landed, FunnelStepType::PostOpened, FunnelStepType::Voted, FunnelStepType::SignedUp, FunnelStepType::Commented,
        FunnelStep::of(FunnelStepType::PostOpened, ['post' => 2]), FunnelStep::of(FunnelStepType::Voted, ['post' => 1]), FunnelStep::of(FunnelStepType::Voted, ['times' => 2]), FunnelStep::of(FunnelStepType::Voted, ['times' => 3]),
    ];

    foreach (range(1, 14) as $ignored) {
        $order = FunnelOrder::cases()[mt_rand(0, 1)];
        $window = FunnelWindow::cases()[mt_rand(0, 3)];
        $picked = $any;
        shuffle($picked);
        $picked = array_slice($picked, 0, mt_rand(2, 5));

        if ($picked[0] instanceof FunnelStep && $picked[0]->times() > 1) {
            $picked[0] = FunnelStepType::Landed;
        }

        if ($order === FunnelOrder::InOrder && ! in_array($window, [FunnelWindow::Visit, FunnelWindow::Day], true)) {
            foreach (range(1, mt_rand(1, 2)) as $ignoredToo) {
                $picked[mt_rand(1, count($picked) - 1)] = FunnelStep::of(FunnelStepType::CameBack, [[], ['to_day' => 1], ['to_day' => 2], ['from_day' => 2, 'to_day' => 2], ['from_day' => 2, 'to_day' => 3]][mt_rand(0, 4)]);
            }
        }

        if ($order === FunnelOrder::AnyOrder && count(array_filter($picked, fn ($step): bool => $step === FunnelStepType::Landed)) > 1) {
            continue;
        }

        $funnel = funnelOf($picked, $window, $order);
        $period = funnelPeriod('2026-11-08', ['2026-11-12', '2026-11-30'][mt_rand(0, 1)]);

        // Now and then stopped at a moment, as the day before today is.
        if (mt_rand(0, 3) === 0) {
            $period = AnalyticsPeriod::read('today', null, null, CarbonImmutable::now(), 400, 93)->previous() ?? $period;
        }

        expect((array) countFunnel($funnel, $period))->toBe((array) countedByHand($funnel, $period, $journeys), json_encode($funnel->toArray()).' to '.$period->toDay.($period->arrivedBefore === null ? '' : ' stopped'));
    }
})->with(range(1, 12));
