<?php

use App\Actions\Analytics\NumberMembersAction;
use App\Actions\Analytics\RecordHeldBrowserStayAction;
use App\Actions\Analytics\RefreshAnalyticsMomentsAction;
use App\Actions\Analytics\RefreshAnalyticsVisitsAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Actions\Games\GameEventRecorder;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Users\PurgeUnconfirmedAccountAction;
use App\Enums\AnalyticsStep;
use App\Enums\GameEventType;
use App\Enums\TrafficChannel;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\TrafficCampaign;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;

/*
 * The moments of what is done in games, and of the medals and the streak days
 * members reach (analytics_moments): each event of a play a step of the
 * person whose visit it began on, in the session it was done in — gone on
 * with on another day too; a medal but for one given for the past or taken
 * back; a streak by how many days it reached.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00'));
});

/**
 * A play begun on the visit, a minute after it came, with the events given
 * by the moment of each: a type, and what it carries.
 *
 * @param  array<string, array{0: GameEventType, 1?: array<string, int|string|null>}>  $events
 */
function playOn(TrafficVisit $visit, array $events, array $attributes = []): GameAttempt
{
    $attempt = GameAttempt::factory()->create(['traffic_visit_id' => $visit->id, 'visitor_hash' => $visit->visitor_hash, 'started_at' => $visit->arrived_at->addMinute(), ...$attributes]);

    foreach ($events as $at => [$type, $carries]) {
        (new GameEvent)->forceFill([
            'game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => $attempt->id, 'audience' => $attempt->audience,
            'visitor_hash' => $attempt->visitor_hash, 'type' => $type, 'occurred_at' => $at, ...$carries,
        ])->save();
    }

    return $attempt;
}

function streakDay(User $member, string $day, string $at, int $acted = 1): void
{
    EngagementFact::query()->forceCreate(['owner' => 'u:'.$member->id, 'user_id' => $member->id, 'signal' => 'streak.day', 'subject' => 'day:'.$day, 'occurred_at' => $at, 'local_day' => $day, 'value' => $acted, 'created_at' => $at]);
}

function medalGiven(User $member, int $medal, string $at, array $attributes = []): EngagementMedalAward
{
    return EngagementMedalAward::query()->create(['user_id' => $member->id, 'medal_id' => $medal, 'tier' => 2, 'source' => EngagementMedalAward::BY_RULE, 'awarded_at' => $at, ...$attributes]);
}

it('keeps the moment of everything done in a play, with the game, its version and which round, step or way it was', function () {
    $visit = analyticsVisit('ann', ['last_seen_at' => '2026-11-15 10:30:00', 'game_id' => null]);
    $attempt = playOn($visit, [
        '2026-11-15 10:01:00' => [GameEventType::Started, []],
        '2026-11-15 10:02:00' => [GameEventType::RoundAnswered, ['round_index' => 0]],
        '2026-11-15 10:03:00' => [GameEventType::RoundAnswered, ['round_index' => 1]],
        '2026-11-15 10:04:00' => [GameEventType::Completed, []],
        '2026-11-15 10:05:00' => [GameEventType::StepViewed, ['step_type' => 'email_capture', 'step_key' => 'leave-email']],
        '2026-11-15 10:06:00' => [GameEventType::EmailCaptured, []],
        '2026-11-15 10:07:00' => [GameEventType::ResultViewed, ['step_type' => 'full_result']],
        '2026-11-15 10:08:00' => [GameEventType::GoalReached, ['step_type' => 'result']],
        '2026-11-15 10:09:00' => [GameEventType::ShareClicked, ['provider' => 'x']],
        '2026-11-15 10:10:00' => [GameEventType::DuelStarted, ['round_index' => 3, 'provider' => 'rival']],
        '2026-11-15 10:11:00' => [GameEventType::DuelFinished, ['round_index' => 3, 'provider' => 'won']],
        '2026-11-15 10:12:00' => [GameEventType::LadderCompleted, ['round_index' => 3]],
        '2026-11-15 10:13:00' => [GameEventType::Replay, []],
        '2026-11-15 10:14:00' => [GameEventType::Exit, ['step_type' => 'feed']],
        // Told of the play, but no step of its own.
        '2026-11-15 10:15:00' => [GameEventType::Halfway, ['round_index' => 1]],
    ]);
    $game = $attempt->game_id;

    writeMoments();

    expect(momentsWritten(browserKey('ann')))->toBe([
        '15 10:00 arrived', "15 10:01 game_seen {$game}", "15 10:01 game_started {$game}", "15 10:02 round_answered {$game}1", "15 10:03 round_answered {$game}2", "15 10:04 game_finished {$game}",
        "15 10:05 flow_step_seen {$game}leave-email", "15 10:06 game_email_left {$game}", "15 10:07 result_seen {$game}type:full_result", "15 10:08 game_goal_reached {$game}result", "15 10:09 result_shared {$game}x",
        "15 10:10 duel_started {$game}3", "15 10:11 duel_finished {$game}3:won", "15 10:12 ladder_finished {$game}", "15 10:13 game_replayed {$game}", "15 10:14 game_left {$game}feed",
    ])
        ->and(AnalyticsMoment::query()->where('subject', $game)->distinct()->pluck('version_id')->all())->toBe([$attempt->version_id])
        ->and(AnalyticsMoment::query()->distinct()->pluck('session_id')->all())->toBe([$visit->entry_visit_id ?? $visit->id])
        ->and(writeMoments())->toBe(0);
});

it('tells leaving a play that has no result yet from what was done after one', function (GameEventType $result) {
    $visit = analyticsVisit('ann', ['last_seen_at' => '2026-11-15 10:40:00']);
    $left = playOn($visit, ['2026-11-15 10:01:00' => [GameEventType::Started, []], '2026-11-15 10:07:00' => [GameEventType::Exit, ['step_type' => 'feed']]]);
    // Another play, finished before the first was left.
    playOn($visit, ['2026-11-15 10:03:00' => [GameEventType::Started, []], '2026-11-15 10:05:00' => [$result, ['round_index' => 1, 'step_type' => 'result']], '2026-11-15 10:06:00' => [GameEventType::Exit, ['step_type' => 'feed']]], ['game_id' => $left->game_id]);
    writeMoments();
    $of = fn (AnalyticsStep $step): array => AnalyticsMoment::query()->where('step', $step)->get()->map(fn (AnalyticsMoment $moment): array => [gmdate('H:i', $moment->happened_at), $moment->subject, $moment->detail])->all();

    expect($of(AnalyticsStep::GameQuit))->toBe([['10:07', $left->game_id, 'feed']])
        ->and($of(AnalyticsStep::GameLeft))->toBe([['10:06', $left->game_id, 'feed']]);
})->with(['finished' => GameEventType::Completed, 'its result seen' => GameEventType::ResultViewed, 'a duel finished' => GameEventType::DuelFinished, 'its ladder finished' => GameEventType::LadderCompleted]);

it('takes what a member does in a paid click’s play from another browser of theirs for no return to the click', function () {
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['holds_until' => '2026-11-22 10:00:00']);
    $ann = memberOf('ann', '2026-11-15 10:10:00');
    linkBrowser($ann, 'phone', '2026-11-16 09:00:00');
    $phone = analyticsVisit('phone', ['arrived_at' => '2026-11-17 09:00:00', 'network_day' => '2026-11-17', 'last_seen_at' => '2026-11-17 09:20:00']);
    $play = playOn($click, ['2026-11-15 10:01:00' => [GameEventType::Started, []], '2026-11-17 09:05:00' => [GameEventType::DuelFinished, ['round_index' => 1, 'provider' => 'won', 'user_id' => $ann->id]]]);
    writeMoments();

    expect(momentOf(AnalyticsStep::DuelFinished, $play->game_id)->session_id)->toBe($phone->id)
        ->and(AnalyticsMoment::query()->where('step', AnalyticsStep::CameBack)->exists())->toBeFalse();
});

it('counts leaving a play gone on with on a later visit with that visit', function () {
    $play = playOn(analyticsVisit('ann', ['network_day' => '2026-11-14']), ['2026-11-14 10:01:00' => [GameEventType::Started, []]]);
    $later = analyticsVisit('ann', ['arrived_at' => '2026-11-17 09:00:00', 'network_day' => '2026-11-17', 'last_seen_at' => '2026-11-17 09:20:00']);
    (new GameEvent)->forceFill(['game_id' => $play->game_id, 'version_id' => $play->version_id, 'attempt_id' => $play->id, 'audience' => $play->audience, 'type' => GameEventType::Exit, 'step_type' => 'feed', 'occurred_at' => '2026-11-17 09:10:00'])->save();
    writeMoments();

    expect(momentOf(AnalyticsStep::GameQuit, $play->game_id))->session_id->toBe($later->id)->day->toBe('2026-11-17');
});

it('sees a game as its page opens, and one a paid click or a shared result came before, as it is played', function () {
    $game = GameAttempt::factory()->create()->game_id;
    analyticsVisit('page', ['game_id' => $game, 'landing_key' => 'games.play:'.$game]);
    $entry = analyticsVisit('inside', ['landing_key' => 'home']);
    analyticsVisit('inside', ['game_id' => $game, 'landing_key' => 'home', 'entry_visit_id' => $entry->id, 'arrived_at' => '2026-11-15 10:20:00']);
    analyticsVisit('result', ['game_id' => $game, 'landing_key' => 'games.result:'.$game]);
    $click = analyticsClick('click', TrafficCampaign::factory()->create(), ['game_id' => $game, 'landing_key' => 'posts.show', 'holds_until' => '2026-11-22 10:00:00']);
    playOn($click, ['2026-11-16 09:00:00' => [GameEventType::Started, []]], ['game_id' => $game]);
    analyticsVisit('never opened', ['game_id' => $game, 'landing_key' => 'games.play:'.$game, 'opened_at' => null]);

    writeMoments();
    $seen = fn (string $browser): array => array_values(array_filter(momentsWritten(browserKey($browser)), fn (string $moment): bool => str_contains($moment, 'game_seen')));

    expect([$seen('page'), $seen('inside'), $seen('result'), $seen('click'), $seen('never opened')])
        ->toBe([["15 10:00 game_seen {$game}"], ["15 10:20 game_seen {$game}"], [], ["16 09:00 game_seen {$game}"], []]);
});

it('puts what is done in a play gone on with another day in the session it is done in, counted with the visit it began on', function () {
    $began = analyticsVisit('ann', ['network_day' => '2026-11-14']);
    $attempt = playOn($began, ['2026-11-14 10:01:00' => [GameEventType::Started, []]]);
    $back = analyticsVisit('ann', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 09:00:00']);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 09:05:00'));
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    expect(AnalyticsMoment::query()->where('step', AnalyticsStep::GameStarted)->exists())->toBeTrue();

    // Its third duel three days on, twenty-five minutes after the page was opened, and its fourth as long after that.
    foreach (['2026-11-17 09:25:00' => 3, '2026-11-17 09:50:00' => 4, '2026-11-17 11:00:00' => 5] as $at => $rung) {
        (new GameEvent)->forceFill(['game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => $attempt->id, 'audience' => $attempt->audience, 'type' => GameEventType::DuelFinished, 'round_index' => $rung, 'provider' => 'won', 'occurred_at' => $at])->save();
    }

    // The day the play began on is not told: the plays gone on with are found by the day they were.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    $duel = fn (int $rung): AnalyticsMoment => AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->where('detail', $rung.':won')->sole();

    expect($duel(3))->visit_id->toBe($began->id)->session_id->toBe($back->entry_visit_id ?? $back->id)->day->toBe('2026-11-17')
        ->and($duel(4)->session_id)->toBe($back->entry_visit_id ?? $back->id)
        ->and($duel(5))->session_id->toBeNull()->day->toBe('2026-11-17')
        ->and(writeMoments())->toBe(0);
});

it('puts a member’s vote after a duel of an older play on the visit they are on', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    $began = analyticsVisit('ann', ['network_day' => '2026-11-14']);
    $back = analyticsVisit('ann', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 09:00:00']);
    playOn($began, ['2026-11-14 10:01:00' => [GameEventType::Started, []], '2026-11-17 09:20:00' => [GameEventType::DuelStarted, ['round_index' => 2]]]);
    $vote = votedAt($ann, '2026-11-17 09:45:00');

    writeMoments();

    expect(momentOf(AnalyticsStep::PostVoted, $vote))->visit_id->toBe($back->id)->session_id->toBe($back->entry_visit_id ?? $back->id);
});

it('tells how a visit came when that is a step: from a notification, or in the installed app', function () {
    analyticsVisit('push', ['channel' => TrafficChannel::Push, 'origin' => 'streak']);
    analyticsVisit('app', ['channel' => TrafficChannel::App]);
    analyticsVisit('search', ['channel' => TrafficChannel::Search, 'origin' => 'google']);

    writeMoments();

    expect([momentsWritten(browserKey('push')), momentsWritten(browserKey('app')), momentsWritten(browserKey('search'))])
        ->toBe([['15 10:00 arrived push:streak'], ['15 10:00 arrived app'], ['15 10:00 arrived']]);
});

it('records which step of its flow a play came to', function () {
    $attempt = GameAttempt::factory()->create();
    app(GameEventRecorder::class)->record(GameEventType::StepViewed, (int) $attempt->game_id, new GameVisitor($attempt->audience, null, $attempt->visitor_hash), attempt: $attempt, detail: ['step_type' => 'share', 'step_key' => 'share-2']);

    expect(GameEvent::query()->sole())->step_type->toBe('share')->step_key->toBe('share-2');
});

it('keeps the medals a member earned, but those given for the past, taken back or a member of staff’s', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    [$first, $second, $third, $fourth] = EngagementMedal::query()->orderBy('id')->limit(4)->pluck('id')->all();
    medalGiven($ann, $first, '2026-11-15 10:00:00');
    medalGiven($ann, $second, '2026-11-15 11:00:00', ['tier' => 0, 'source' => EngagementMedalAward::BY_HAND]);
    medalGiven($ann, $third, '2026-11-15 12:00:00', ['source' => EngagementMedalAward::FROM_HISTORY]);
    $back = medalGiven($ann, $fourth, '2026-11-15 13:00:00');
    medalGiven(User::factory()->admin()->create(), $first, '2026-11-15 10:00:00');
    writeMoments();
    $medals = fn (): array => AnalyticsMoment::query()->where('step', AnalyticsStep::MedalEarned)->orderBy('happened_at')->get()->map(fn (AnalyticsMoment $moment): string => $moment->person_key.' '.$moment->subject.' '.$moment->detail)->all();

    expect($medals())->toBe([browserKey('ann')." {$first} 2", browserKey('ann')." {$second} 0", browserKey('ann')." {$fourth} 2"]);

    app(ManageMedalsAction::class)->revoke(User::factory()->admin()->create(), $back, 'Given by mistake');
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);

    expect($medals())->toBe([browserKey('ann')." {$first} 2", browserKey('ann')." {$second} 0"]);
});

it('keeps how many days in a row a streak reached, those a freeze kept counted, from the first again after a miss', function () {
    $ann = memberOf('ann', '2026-11-10 09:00:00');

    foreach (['2026-11-12' => '2026-11-12 10:00:00', '2026-11-14' => '2026-11-14 10:00:00', '2026-11-15' => '2026-11-15 23:30:00', '2026-11-17' => '2026-11-17 10:00:00'] as $day => $at) {
        streakDay($ann, $day, $at);
    }

    // Kept by a freeze, and counted once they were back.
    streakDay($ann, '2026-11-16', '2026-11-17 10:00:00', 0);
    writeMoments();

    expect(array_values(array_filter(momentsWritten(), fn (string $moment): bool => str_contains($moment, 'streak'))))
        ->toEqualCanonicalizing(['14 10:00 streak_reached 1', '15 23:30 streak_reached 2', '17 10:00 streak_reached 3', '17 10:00 streak_reached 4'])
        ->and(writeMoments())->toBe(0);
});

it('forgets the medals and the streak of a member with the account', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    analyticsVisit('ann', ['network_day' => '2026-11-14']);
    medalGiven($ann, (int) EngagementMedal::query()->min('id'), '2026-11-15 10:00:00');
    streakDay($ann, '2026-11-15', '2026-11-15 10:00:00');
    writeMoments();
    expect(AnalyticsMoment::query()->whereIn('step', AnalyticsStep::ofEngagement())->count())->toBe(2);

    app(AnonymizeUserAccountAction::class)->execute($ann);

    expect(AnalyticsMoment::query()->whereIn('step', AnalyticsStep::ofEngagement())->exists())->toBeFalse()
        ->and(writeMoments())->toBe(0);
});

it('leaves a visit to whoever it was of when its play is gone on with after another account signed in', function () {
    $ann = memberOf('pc', '2026-11-14 09:00:00');
    $annsVisit = analyticsVisit('pc', ['network_day' => '2026-11-14']);
    playOn($annsVisit, ['2026-11-14 10:01:00' => [GameEventType::Started, []], '2026-11-17 09:00:00' => [GameEventType::DuelFinished, ['round_index' => 1, 'provider' => 'won']]]);
    $bob = User::factory()->create();
    linkBrowser($bob, 'pc', '2026-11-16 09:00:00');

    // A guest's visit, then signed in to an account they had, and their play gone on with.
    playOn(analyticsVisit('phone', ['network_day' => '2026-11-14']), ['2026-11-14 10:01:00' => [GameEventType::Started, []], '2026-11-16 09:00:00' => [GameEventType::DuelFinished, ['round_index' => 1, 'provider' => 'won']]]);
    linkBrowser($bob, 'phone', '2026-11-15 09:00:00');

    writeMoments();

    expect(momentsWritten(browserKey('pc')))->toHaveCount(6)
        ->and(momentsWritten(browserKey('phone')))->toHaveCount(4)
        ->and(AnalyticsMoment::query()->whereNotIn('person_key', [browserKey('pc'), browserKey('phone')])->exists())->toBeFalse();

    // Whose they are is told the same way when an account goes: never the other’s of its browser.
    app(AnonymizeUserAccountAction::class)->execute($ann);
    $bobs = app(NumberMembersAction::class)->handle([$bob->id])[$bob->id];

    expect(AnalyticsMoment::query()->where('visit_id', $annsVisit->id)->where('person_key', $bobs)->exists())->toBeFalse()
        ->and(writeMoments())->toBe(0);
});

it('knows by other plays that the session a play is gone on with in still goes on', function (bool $paid, bool $signedIn) {
    // A play of somebody signed in names no browser.
    $by = $signedIn ? memberOf('ann', '2026-11-04 09:00:00')->id : null;
    // Two plays of days ago, both gone on with after the browser came back; on a paid click, after a play of its own too.
    [$first, $second] = array_map(fn (string $day): GameAttempt => playOn(analyticsVisit('ann', ['network_day' => $day]), [$day.' 10:01:00' => [GameEventType::Started, ['user_id' => $by]]], $signedIn ? ['visitor_hash' => null, 'user_id' => $by] : []), ['2026-11-05', '2026-11-06']);
    $at = ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 09:00:00'];
    $back = $paid ? analyticsClick('ann', TrafficCampaign::factory()->create(), [...$at, 'holds_until' => '2026-11-24 09:00:00']) : analyticsVisit('ann', $at);

    if ($paid) {
        playOn($back, ['2026-11-17 09:20:00' => [GameEventType::Started, ['user_id' => $by]]], $signedIn ? ['visitor_hash' => null, 'user_id' => $by] : []);
    }

    foreach ([[$first, $paid ? '09:45' : '09:25'], [$second, $paid ? '10:10' : '09:50']] as [$play, $then]) {
        (new GameEvent)->forceFill(['game_id' => $play->game_id, 'version_id' => $play->version_id, 'attempt_id' => $play->id, 'audience' => $play->audience, 'user_id' => $by, 'type' => GameEventType::DuelFinished, 'round_index' => 3, 'provider' => 'won', 'occurred_at' => "2026-11-17 {$then}:00"])->save();
    }

    writeMoments('2026-11-17', '2026-11-05', '2026-11-06');

    expect(AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->pluck('session_id')->all())->toBe([$back->id, $back->id]);
})->with(['a visit the site recorded' => false, 'a paid click' => true])->with(['a guest' => false, 'somebody signed in' => true]);

it('takes what is done in a paid click’s play on another visit for no return to the click, nor a goal reached', function () {
    $first = analyticsClick('ann', TrafficCampaign::factory()->create(), ['holds_until' => '2026-11-22 10:00:00']);
    $second = analyticsClick('ann', TrafficCampaign::factory()->create(), ['arrived_at' => '2026-11-17 09:00:00', 'network_day' => '2026-11-17', 'holds_until' => '2026-11-24 09:00:00']);
    playOn($first, [
        '2026-11-15 10:01:00' => [GameEventType::Started, []],
        '2026-11-16 12:00:00' => [GameEventType::GoalReached, ['step_type' => 'confirmed']],
        '2026-11-17 09:05:00' => [GameEventType::DuelFinished, ['round_index' => 1, 'provider' => 'won']],
        '2026-11-19 08:00:00' => [GameEventType::DuelFinished, ['round_index' => 2, 'provider' => 'won']],
    ]);
    writeMoments();

    expect(momentOf(AnalyticsStep::CameBack))->visit_id->toBe($first->id)->day->toBe('2026-11-19')
        ->and(AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->orderBy('happened_at')->pluck('session_id')->all())->toBe([$second->id, null]);
});

it('takes the session still going on for the one another play was done in, not one begun later and over', function () {
    $ann = memberOf('phone', '2026-11-04 09:00:00');
    linkBrowser($ann, 'laptop', '2026-11-04 10:00:00');
    $plays = array_map(fn (string $day): GameAttempt => playOn(analyticsVisit('phone', ['network_day' => $day]), [$day.' 10:01:00' => [GameEventType::Started, ['user_id' => $ann->id]]]), ['2026-11-05', '2026-11-06']);
    $long = analyticsVisit('laptop', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 09:00:00', 'last_seen_at' => '2026-11-17 10:00:00']);
    analyticsVisit('phone', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 09:05:00', 'last_seen_at' => '2026-11-17 09:10:00']);

    foreach (['10:10', '10:35'] as $n => $then) {
        (new GameEvent)->forceFill(['game_id' => $plays[$n]->game_id, 'version_id' => $plays[$n]->version_id, 'attempt_id' => $plays[$n]->id, 'audience' => $plays[$n]->audience, 'user_id' => $ann->id, 'type' => GameEventType::DuelFinished, 'round_index' => 3, 'provider' => 'won', 'occurred_at' => "2026-11-17 {$then}:00"])->save();
    }

    writeMoments('2026-11-17', '2026-11-05', '2026-11-06');

    expect(AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->pluck('session_id')->all())->toBe([$long->id, $long->id]);
});

it('knows by all a paid click recorded that its session goes on in a play begun before it', function () {
    $play = playOn(analyticsVisit('ann', ['network_day' => '2026-11-14']), ['2026-11-14 10:01:00' => [GameEventType::Started, []]]);
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['arrived_at' => '2026-11-17 09:00:00', 'network_day' => '2026-11-17', 'holds_until' => '2026-11-24 09:00:00']);
    // The post belongs to its session by its play alone.
    playOn($click, ['2026-11-17 09:20:00' => [GameEventType::Started, []]]);
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-17 09:45:00']);
    (new GameEvent)->forceFill(['game_id' => $play->game_id, 'version_id' => $play->version_id, 'attempt_id' => $play->id, 'audience' => $play->audience, 'type' => GameEventType::DuelFinished, 'round_index' => 3, 'provider' => 'won', 'occurred_at' => '2026-11-17 10:10:00'])->save();
    writeMoments('2026-11-17', '2026-11-14');

    expect(momentOf(AnalyticsStep::DuelFinished, $play->game_id)->session_id)->toBe($click->id);
});

it('knows by the pages of a paid click that its session goes on in a play begun before it', function () {
    $play = playOn(analyticsVisit('ann', ['network_day' => '2026-11-14']), ['2026-11-14 10:01:00' => [GameEventType::Started, []]]);
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['arrived_at' => '2026-11-17 09:00:00', 'network_day' => '2026-11-17', 'holds_until' => '2026-11-24 09:00:00']);
    app(RecordHeldBrowserStayAction::class)->handle($click, CarbonImmutable::parse('2026-11-17 09:25:00'));
    (new GameEvent)->forceFill(['game_id' => $play->game_id, 'version_id' => $play->version_id, 'attempt_id' => $play->id, 'audience' => $play->audience, 'type' => GameEventType::DuelFinished, 'round_index' => 3, 'provider' => 'won', 'occurred_at' => '2026-11-17 09:50:00'])->save();
    writeMoments('2026-11-17', '2026-11-14');

    expect(momentOf(AnalyticsStep::DuelFinished, $play->game_id)->session_id)->toBe($click->id);
});

it('puts a play gone on with after a paid click in the click’s session while that goes on', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    $began = analyticsVisit('ann', ['network_day' => '2026-11-14']);
    $click = analyticsClick('ann', TrafficCampaign::factory()->create(), ['arrived_at' => '2026-11-17 09:00:00', 'network_day' => '2026-11-17', 'holds_until' => '2026-11-24 09:00:00']);
    analyticsVisitPost($click, 5, ['first_at' => '2026-11-17 09:25:00']);
    playOn($began, [
        '2026-11-14 10:01:00' => [GameEventType::Started, []],
        '2026-11-17 09:50:00' => [GameEventType::DuelFinished, ['round_index' => 1, 'provider' => 'won']],
        '2026-11-17 14:00:00' => [GameEventType::DuelFinished, ['round_index' => 2, 'provider' => 'won']],
    ]);
    $vote = votedAt($ann, '2026-11-17 10:15:00');

    writeMoments();
    $session = fn (AnalyticsMoment $moment): ?int => $moment->session_id;

    expect($session(AnalyticsMoment::query()->where('detail', '1:won')->sole()))->toBe($click->id)
        ->and($session(AnalyticsMoment::query()->where('detail', '2:won')->sole()))->toBeNull()
        ->and($session(momentOf(AnalyticsStep::PostVoted, $vote)))->toBe($click->id);
});

it('puts a member’s play gone on with on another device of theirs in the session there', function () {
    $ann = memberOf('phone', '2026-11-14 09:00:00');
    linkBrowser($ann, 'pc', '2026-11-15 09:00:00');
    $began = analyticsVisit('phone', ['network_day' => '2026-11-14']);
    $there = analyticsVisit('pc', ['network_day' => '2026-11-17', 'arrived_at' => '2026-11-17 09:00:00']);
    playOn($began, [
        '2026-11-14 10:01:00' => [GameEventType::Started, ['user_id' => $ann->id]],
        '2026-11-17 09:10:00' => [GameEventType::DuelFinished, ['round_index' => 1, 'provider' => 'won', 'user_id' => $ann->id]],
    ]);

    writeMoments();

    expect(momentOf(AnalyticsStep::DuelFinished, (int) GameAttempt::query()->value('game_id')))->session_id->toBe($there->id)->visit_id->toBe($began->id);
});

it('counts a game first played long after its visit came when it was played, and not on that visit', function () {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-14', 'landing_key' => 'games.result:7', 'last_seen_at' => '2026-11-14 10:05:00']);
    playOn($visit, ['2026-11-15 08:00:00' => [GameEventType::Started, []]]);

    writeMoments();

    expect(AnalyticsMoment::query()->whereIn('step', ['game_seen', 'game_started'])->get()->map(fn (AnalyticsMoment $moment): array => [$moment->day, $moment->session_id])->all())
        ->toBe([['2026-11-15', null], ['2026-11-15', null]]);
});

it('counts a long streak whole, and the days freezes kept however many they were', function () {
    $ann = memberOf('ann', '2026-09-01 09:00:00');

    foreach (range(0, 55) as $day) {
        $on = CarbonImmutable::parse('2026-09-20')->addDays($day)->toDateString();
        streakDay($ann, $on, $on.' 10:00:00');
    }

    $bob = memberOf('bob', '2026-11-01 09:00:00');
    streakDay($bob, '2026-11-03', '2026-11-03 10:00:00');

    foreach (range(4, 13) as $day) {
        streakDay($bob, sprintf('2026-11-%02d', $day), '2026-11-14 10:00:00', 0);
    }

    streakDay($bob, '2026-11-14', '2026-11-14 10:00:00');
    writeMoments();
    $reached = fn (string $of): array => AnalyticsMoment::query()->where('step', AnalyticsStep::StreakReached)->where('person_key', browserKey($of))->orderBy('subject')->pluck('subject')->all();

    expect($reached('ann'))->toBe([56])->and($reached('bob'))->toBe(range(2, 12));
});

it('forgets the medals and the streak of whoever created an account its owner takes back', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    medalGiven($ann, (int) EngagementMedal::query()->min('id'), '2026-11-15 10:00:00');
    streakDay($ann, '2026-11-15', '2026-11-15 10:00:00');
    writeMoments();

    app(ForgetAccountEngagementAction::class)->handle($ann->id);

    expect(AnalyticsMoment::query()->whereIn('step', AnalyticsStep::ofEngagement())->exists())->toBeFalse()
        ->and(momentOf(AnalyticsStep::SignedUp)->person_key)->toBe(browserKey('ann'));
});

it('doesn’t write back the medals and the streak of an account taken back while its day is read', function () {
    $ann = memberOf('ann', '2026-11-14 09:00:00');
    medalGiven($ann, (int) EngagementMedal::query()->min('id'), '2026-11-15 10:00:00');
    streakDay($ann, '2026-11-15', '2026-11-15 10:00:00');
    $forgotten = false;
    // At the first statement of the write: after everything the day has of them is read.
    DB::beforeExecuting(function (string $sql) use (&$forgotten, $ann): void {
        if (! $forgotten && str_contains($sql, 'anonymized_at') && str_starts_with($sql, 'select')) {
            $forgotten = true;
            app(ForgetAccountEngagementAction::class)->handle($ann->id);
        }
    });

    app(RefreshAnalyticsMomentsAction::class)->ofMembers('2026-11-15');

    expect($forgotten)->toBeTrue()
        ->and(AnalyticsMoment::query()->whereIn('step', AnalyticsStep::ofEngagement())->exists())->toBeFalse();
});

it('reads a play gone on with again when the moments of its day are filled after a failure', function () {
    $began = analyticsVisit('ann', ['network_day' => '2026-11-14']);
    $attempt = playOn($began, ['2026-11-14 10:01:00' => [GameEventType::Started, []]]);
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    (new GameEvent)->forceFill(['game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => $attempt->id, 'audience' => $attempt->audience, 'type' => GameEventType::DuelFinished, 'round_index' => 3, 'provider' => 'won', 'occurred_at' => '2026-11-18 11:59:00'])->save();
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->atLeast()->once();
    $broken = true;
    DB::beforeExecuting(function (string $sql) use (&$broken): void {
        if ($broken && str_starts_with($sql, 'insert') && str_contains($sql, 'analytics_moments')) {
            throw new RuntimeException('no moments today');
        }
    });
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    expect(AnalyticsRollupState::current()->moments_filled_at)->toBeNull();
    $broken = false;

    // Three days on, when the day it was gone on with is no longer read anew by itself.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00'));
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);

    expect(AnalyticsRollupState::current()->moments_filled_at)->not->toBeNull()
        ->and(AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->sole()->visit_id)->toBe($began->id);
});

it('takes away what an account never confirmed did in a guest’s play that stays', function () {
    $visit = analyticsVisit('ann', ['network_day' => '2026-11-02', 'arrived_at' => '2026-11-02 10:00:00']);
    $attempt = playOn($visit, ['2026-11-02 10:01:00' => [GameEventType::Started, []]]);
    $eve = User::factory()->unverified()->create(['created_at' => '2026-11-03 09:00:00']);
    (new GameEvent)->forceFill(['game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'attempt_id' => $attempt->id, 'audience' => $attempt->audience, 'user_id' => $eve->id, 'type' => GameEventType::DuelFinished, 'round_index' => 1, 'provider' => 'won', 'occurred_at' => '2026-11-03 10:00:00'])->save();
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);
    expect(AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->exists())->toBeTrue();

    app(PurgeUnconfirmedAccountAction::class)->handle($eve->id, now()->subDays(7));
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 60);

    expect(AnalyticsMoment::query()->where('step', AnalyticsStep::DuelFinished)->exists())->toBeFalse()
        ->and(AnalyticsMoment::query()->where('step', AnalyticsStep::GameStarted)->exists())->toBeTrue();
});
