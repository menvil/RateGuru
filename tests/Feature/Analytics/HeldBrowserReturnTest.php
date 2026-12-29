<?php

use App\Actions\Analytics\RecordUserActivityAction;
use App\Actions\Analytics\RecordVisitPostAction;
use App\Actions\Analytics\RefreshAnalyticsMomentsAction;
use App\Actions\Traffic\OpenTrafficVisitAction;
use App\Enums\AnalyticsStep;
use App\Enums\GameEventType;
use App\Enums\TrafficDevice;
use App\Models\AnalyticsDirtyDay;
use App\Models\AnalyticsMoment;
use App\Models\Game;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\Post;
use App\Models\TrafficCampaign;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitPost;
use App\Models\TrafficVisitStay;
use App\Support\Geo\GeoLocation;
use App\Support\Traffic\Capture\ArrivalToken;
use App\Support\Traffic\Capture\VisitorSignals;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * Coming back while a paid click still holds the browser: no visit is
 * recorded of it and the click stays as it was, so the times the visitor was
 * on the site are kept beside the click, and each later day they came back on
 * is a step of its own among the moments of the click's.
 */

beforeEach(function () {
    recordTraffic(site: true);
    $this->travelTo(CarbonImmutable::parse('2026-11-19 12:00:00'));
});

/** A page of the site without a game ran in the browser at the moment given (UTC, of November 2026). */
function feedRuns(string $browser, string $at): ?int
{
    test()->travelTo($now = CarbonImmutable::parse('2026-11-'.$at));
    $hash = hash('sha256', $browser);
    $arrival = ArrivalToken::make(['channel' => 'direct', 'route' => 'feed', 'path' => '/'], $hash, $now->getTimestamp());

    return app(OpenTrafficVisitAction::class)->handle($arrival, $hash, null, null, null, new VisitorSignals(TrafficDevice::Desktop, 0, new GeoLocation, null, null, null, null, null, null, '/'), $now);
}

/** Ann's click of 15 November, 10:00, that holds her browser for a week. */
function heldClick(array $attributes = []): TrafficVisit
{
    return analyticsClick('ann', TrafficCampaign::factory()->create(), ['holds_until' => '2026-11-22 10:00:00', ...$attributes]);
}

/** @return list<string> each return written, as "16 09:00" */
function returnsWritten(): array
{
    return array_values(AnalyticsMoment::query()->where('step', AnalyticsStep::CameBack)->orderBy('happened_at')->pluck('happened_at')->map(fn (int $at): string => gmdate('d H:i', $at))->all());
}

/** @return list<string> each stay kept, as "15 10:20-10:40" */
function staysKept(): array
{
    return array_values(TrafficVisitStay::query()->orderBy('began_at')->get()->map(fn (TrafficVisitStay $stay): string => $stay->began_at->format('d H:i').'-'.$stay->last_at->format('H:i'))->all());
}

/** Ann's browser opened the post over the page it was on, no other page run. */
function postOpensOver(string $browser, int $postId, string $at): void
{
    test()->travelTo($now = CarbonImmutable::parse('2026-11-'.$at));
    app(RecordVisitPostAction::class)->viewed(hash('sha256', $browser), $postId, $now);
}

it('keeps each time the visitor of a paid click was there, and leaves the click as it was', function () {
    $click = heldClick();
    $before = $click->refresh()->getAttributes();

    expect(feedRuns('ann', '15 10:20:00'))->toBe($click->id);

    foreach (['15 10:40', '16 09:00', '16 09:10', '16 18:00', '18 07:00'] as $at) {
        feedRuns('ann', $at.':00');
    }

    expect(TrafficVisit::query()->count())->toBe(1)
        ->and($click->refresh()->getAttributes())->toBe($before)
        ->and(staysKept())->toBe(['15 10:20-10:40', '16 09:00-09:10', '16 18:00-18:00', '18 07:00-07:00']);

    writeMoments();

    expect(momentsWritten())->toBe(['15 10:00 arrived', '16 09:00 came_back', '18 07:00 came_back'])
        ->and(AnalyticsMoment::query()->where('step', AnalyticsStep::CameBack)->get(['visit_id', 'session_id'])->toArray())->toBe(array_fill(0, 2, ['visit_id' => $click->id, 'session_id' => null]))
        ->and(writeMoments())->toBe(0);
});

it('is no return to read on past midnight', function () {
    heldClick(['arrived_at' => '2026-11-15 23:40:00']);

    foreach (['15 23:55', '16 00:10', '16 00:30'] as $at) {
        feedRuns('ann', $at.':00');
    }

    writeMoments();
    expect(staysKept())->toBe(['15 23:55-00:30'])->and(returnsWritten())->toBe([]);

    // And coming back the same day after all is one.
    feedRuns('ann', '16 20:00:00');
    writeMoments();
    expect(returnsWritten())->toBe(['16 20:00']);
});

it('counts the posts opened over a page as being there', function () {
    $click = heldClick(['arrived_at' => '2026-11-15 23:20:00']);
    $posts = Post::factory()->count(2)->published()->create(['published_at' => '2026-11-01'])->modelKeys();
    postOpensOver('ann', $posts[0], '15 23:45:00');
    feedRuns('ann', '16 00:05:00');
    postOpensOver('ann', $posts[1], '16 00:30:00');
    feedRuns('ann', '16 00:55:00');
    writeMoments();

    expect(staysKept())->toBe(['15 23:45-00:55'])->and(returnsWritten())->toBe([])
        ->and(momentOf(AnalyticsStep::PostOpened, $posts[1])->session_id)->toBe($click->id);

    feedRuns('ann', '16 20:00:00');
    writeMoments();
    expect(returnsWritten())->toBe(['16 20:00']);
});

it('tells the night’s session from the click’s own, and from a day’s first', function () {
    $click = heldClick();
    feedRuns('ann', '16 09:00:00');
    feedRuns('ann', '16 23:50:00');
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-17 00:10:00']);
    feedRuns('ann', '17 00:15:00');
    feedRuns('ann', '17 00:40:00');
    analyticsVisitPost($click, 8, ['first_at' => '2026-11-17 01:00:00']);
    writeMoments();

    expect(returnsWritten())->toBe(['16 09:00'])
        ->and(AnalyticsMoment::query()->where('step', AnalyticsStep::PostOpened)->pluck('session_id')->all())->toBe([null, null]);
});

it('keeps two pages that ran at once as one stay, whichever is recorded first', function () {
    heldClick();
    feedRuns('ann', '16 09:00:01');
    feedRuns('ann', '16 09:00:00');
    feedRuns('ann', '16 09:00:00');
    feedRuns('ann', '16 09:20:00');
    feedRuns('ann', '16 09:10:00');
    writeMoments();

    // Both of the first second go on together, and are taken for one.
    expect(staysKept())->toBe(['16 09:00-09:20', '16 09:00-09:20'])->and(returnsWritten())->toBe(['16 09:00']);
});

it('keeps what was done last when a page recorded meanwhile had run sooner', function () {
    $click = heldClick();
    $meanwhile = false;
    // The other page's stay is there between looking for one to go on with and beginning one.
    DB::listen(function (QueryExecuted $query) use (&$meanwhile, $click): void {
        if (! $meanwhile && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'traffic_visit_stays')) {
            $meanwhile = true;
            TrafficVisitStay::query()->create(['visit_id' => $click->id, 'began_at' => '2026-11-15 23:58:58', 'last_at' => '2026-11-15 23:58:58']);
        }
    });
    feedRuns('ann', '15 23:58:59');
    // Within a silence of the later of the two alone.
    feedRuns('ann', '16 00:28:59');
    writeMoments();

    expect($meanwhile)->toBeTrue()
        ->and(TrafficVisitStay::query()->max('last_at'))->toStartWith('2026-11-16 00:28:59')
        ->and(returnsWritten())->toBe([]);
});

it('keeps the click’s session going while its visitor is there, for what a member does too', function () {
    $click = heldClick();
    $member = memberOf('ann', '2026-11-15 10:10:00', ['credited_visit_id' => $click->id]);
    feedRuns('ann', '15 10:25:00');
    feedRuns('ann', '15 10:50:00');
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-15 11:15:00']);
    // A stay begun within a silence of that post alone, and another post after it.
    TrafficVisitStay::query()->create(['visit_id' => $click->id, 'began_at' => '2026-11-15 11:40:00', 'last_at' => '2026-11-15 12:20:00']);
    analyticsVisitPost($click, 6, ['first_at' => '2026-11-15 12:45:00']);
    $soon = votedAt($member, '2026-11-15 11:05:00');
    $late = votedAt($member, '2026-11-15 13:20:00');
    writeMoments();

    expect(momentOf(AnalyticsStep::PostOpened, 7)->session_id)->toBe($click->id)
        ->and(momentOf(AnalyticsStep::PostOpened, 6)->session_id)->toBe($click->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $soon)->session_id)->toBe($click->id)
        ->and(momentOf(AnalyticsStep::PostVoted, $late))->session_id->toBeNull()->visit_id->toBe($click->id);
});

it('keeps a return by the ad’s own address, a tab kept', function () {
    $click = heldClick();
    $again = function (string $at) use ($click): void {
        $this->travelTo($now = CarbonImmutable::parse('2026-11-'.$at));
        $hash = hash('sha256', 'ann');
        app(OpenTrafficVisitAction::class)->handle(ArrivalToken::make(['visit' => $click->id], $hash, $now->getTimestamp()), $hash, null, null, null, new VisitorSignals(TrafficDevice::Desktop, 0, new GeoLocation, null, null, null, null, null, null, '/'), $now);
    };
    $again('17 09:00:00');
    writeMoments();

    expect(staysKept())->toBe(['17 09:00-09:00'])->and(returnsWritten())->toBe(['17 09:00']);

    // The page of the click running for the first time is no stay beside it, however far into the second it does.
    TrafficVisitStay::query()->delete();
    $click->forceFill(['opened_at' => null])->save();
    $again('17 10:00:00.418');
    expect(staysKept())->toBe([])->and($click->refresh()->opened_at?->format('d H:i'))->toBe('17 10:00');

    // Nor does one begin once the click holds the browser no more.
    $again('23 09:00:00');
    expect(staysKept())->toBe([]);
});

it('keeps that a game’s page ran in the browser the click held', function () {
    heldClick();
    $this->travelTo($now = CarbonImmutable::parse('2026-11-16 09:00:00'));
    $hash = hash('sha256', 'ann');
    $arrival = ArrivalToken::make(['channel' => 'direct', 'route' => 'games.play', 'path' => '/games/faces'], $hash, $now->getTimestamp());
    app(OpenTrafficVisitAction::class)->handle($arrival, $hash, null, (int) Game::factory()->create()->id, null, new VisitorSignals(TrafficDevice::Desktop, 0, new GeoLocation, null, null, null, null, null, null, '/'), $now);

    expect(staysKept())->toBe(['16 09:00-09:00']);
});

it('has no return of a click whose page never ran, nor before it first did', function (?string $opened, array $returns) {
    $click = heldClick(['opened_at' => $opened]);
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-16 09:05:00']);
    analyticsVisitPost($click, 8, ['first_at' => '2026-11-17 09:00:00']);
    writeMoments();

    expect(returnsWritten())->toBe($returns);
})->with(['never' => [null, []], 'the morning after' => ['2026-11-16 09:00:00', ['17 09:00']]]);

it('has no return at a page of the site that ran before the click’s own first did', function () {
    $click = heldClick(['opened_at' => null]);
    feedRuns('ann', '16 09:00:00');
    feedRuns('ann', '18 09:00:00');
    $click->refresh()->forceFill(['opened_at' => '2026-11-17 09:00:00'])->save();
    writeMoments();

    expect(staysKept())->toBe(['16 09:00-09:00', '18 09:00-09:00'])->and(returnsWritten())->toBe(['18 09:00']);
});

it('reads a return of before the stays were kept from the first thing done on the day', function () {
    $click = heldClick();
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-15 14:00:00']);
    analyticsVisitPost($click, 8, ['first_at' => '2026-11-17 09:00:00']);
    analyticsVisitPost($click, 9, ['first_at' => '2026-11-17 15:00:00']);
    writeMoments();

    expect(returnsWritten())->toBe(['17 09:00']);
});

it('leaves the returns as written once the click’s posts are past their days', function () {
    $click = heldClick(['arrived_at' => '2026-11-15 23:20:00']);
    $post = analyticsVisitPost($click, 7, ['first_at' => '2026-11-15 23:45:00']);
    TrafficVisitStay::query()->create(['visit_id' => $click->id, 'began_at' => '2026-11-16 00:05:00', 'last_at' => '2026-11-16 00:05:00']);
    $return = analyticsVisitPost($click, 8, ['first_at' => '2026-11-18 09:00:00']);
    writeMoments();
    expect(returnsWritten())->toBe(['18 09:00']);

    // With the first post gone the page past midnight would be a return, and with the other that day none.
    $this->travelTo('2027-02-25 12:00:00');
    TrafficVisitPost::query()->whereIn('post_id', [$post->post_id, $return->post_id])->delete();
    writeMoments();

    expect(returnsWritten())->toBe(['18 09:00'])->and(AnalyticsMoment::query()->where('step', AnalyticsStep::PostOpened)->exists())->toBeFalse();
});

it('keeps the returns of a click that comes to its posts’ last day while it is read', function () {
    analyticsVisitPost(heldClick(), 7, ['first_at' => '2026-11-16 09:00:00']);
    writeMoments();
    $last = CarbonImmutable::parse('2026-11-15 10:00:00')->addDays((int) config('traffic.retention_days.visit_details'));

    // Whichever time the clock is looked at is the first past it.
    foreach (range(0, 12) as $nth) {
        $looked = 0;
        CarbonImmutable::setTestNow(function () use (&$looked, $nth, $last): CarbonImmutable {
            return $looked++ < $nth ? $last : $last->addSecond();
        });
        app(RefreshAnalyticsMomentsAction::class)->ofVisits('2026-11-15');
        CarbonImmutable::setTestNow($last);

        expect(returnsWritten())->toBe(['16 09:00']);
    }
});

it('ends with the click’s hold: a visit is recorded from then on', function () {
    $click = heldClick(['holds_until' => '2026-11-16 10:00:00']);
    $visit = feedRuns('ann', '17 09:00:00');
    // Given to the click by a play gone on with, long after.
    analyticsVisitPost($click, 7, ['first_at' => '2026-11-17 15:00:00']);
    writeMoments();

    expect(TrafficVisit::query()->whereKeyNot($click->id)->sole()->id)->toBe($visit)
        ->and(staysKept())->toBe([])
        ->and(returnsWritten())->toBe([]);
});

it('has the click’s day read again once a stay begins on a later one, and not for each page', function () {
    $marks = fn (): int => AnalyticsDirtyDay::query()->count();
    heldClick();
    AnalyticsDirtyDay::query()->delete();
    feedRuns('ann', '15 10:20:00');
    expect($marks())->toBe(0);

    // Long enough after that the click's day is no longer read every minute.
    feedRuns('ann', '20 09:00:00');
    expect(AnalyticsDirtyDay::query()->sole()->day)->toBe('2026-11-15');

    AnalyticsDirtyDay::query()->delete();
    feedRuns('ann', '20 09:10:00');
    feedRuns('ann', '20 09:30:00');
    expect($marks())->toBe(0);
});

it('never loses what the visitor does to a stay that could not be kept', function () {
    $click = heldClick();
    $post = Post::factory()->published()->create(['published_at' => '2026-11-01']);
    Exceptions::fake();
    $sent = [];
    // The database refuses it, and with it, on PostgreSQL, whatever else its transaction asks for.
    DB::connection()->beforeExecuting(function (string $sql) use (&$sent): void {
        $sent[] = $sql;

        if (str_contains($sql, 'traffic_visit_stays')) {
            DB::select('select nothing from no_such_table');
        }
    });

    expect(feedRuns('ann', '16 09:00:00'))->toBe($click->id);
    Exceptions::assertReported(QueryException::class);
    $sent = [];
    app(RecordUserActivityAction::class)->waitingVoteQuietly($post->id, hash('sha256', 'ann'), CarbonImmutable::parse('2026-11-16 09:05:00'), rating: false);

    expect($click->refresh()->votes)->toBe(1)
        ->and(TrafficVisitPost::query()->where('visit_id', $click->id)->sole()->waiting_vote_at?->format('d H:i'))->toBe('16 09:05');
    // Whoever writes both the visit and its day takes the visit first.
    $at = fn (string $of): array => array_keys(array_filter($sent, fn (string $sql): bool => str_contains($sql, $of)));
    expect(min($at('traffic_visit_stays')))->toBeGreaterThan(max([...$at('update "traffic_visits"'), ...$at('update `traffic_visits`')]));
});

it('is no return to a click when the browser came back to something else', function () {
    $campaign = TrafficCampaign::factory()->create();
    $first = heldClick();
    $second = analyticsClick('ann', $campaign, ['arrived_at' => '2026-11-16 10:00:00', 'network_day' => '2026-11-16', 'holds_until' => '2026-11-17 23:00:00']);
    $older = analyticsVisit('ann', ['network_day' => '2026-11-14', 'arrived_at' => '2026-11-14 10:00:00', 'last_seen_at' => '2026-11-14 10:05:00']);
    $play = fn (TrafficVisit $visit): GameAttempt => GameAttempt::factory()->create(['traffic_visit_id' => $visit->id, 'visitor_hash' => $visit->visitor_hash]);
    $plays = ['first' => $play($first), 'older' => $play($older)];
    $round = fn (string $of, string $at, GameEventType $type = GameEventType::RoundAnswered) => (new GameEvent)->forceFill(['game_id' => $plays[$of]->game_id, 'version_id' => $plays[$of]->version_id, 'attempt_id' => $plays[$of]->id, 'audience' => $plays[$of]->audience, 'type' => $type, 'round_index' => 0, 'step_type' => 'confirmed', 'occurred_at' => '2026-11-'.$at.':00'])->save();

    // Back to the second click, and a round in the first one's tab minutes after.
    feedRuns('ann', '17 09:00:00');
    $round('first', '17 09:05');
    // The same, of before the stays were kept: a post is all the second recorded.
    analyticsVisitPost($second, 7, ['first_at' => '2026-11-17 15:00:00']);
    $round('first', '17 15:10');
    // Still there as the second's hold ends, and on the first's again.
    feedRuns('ann', '17 22:55:00');
    feedRuns('ann', '17 23:05:00');
    feedRuns('ann', '17 23:20:00');
    // A round of an older visit's play between two pages.
    $round('older', '17 23:45');
    $round('older', '18 00:10');
    feedRuns('ann', '18 00:35:00');
    writeMoments('2026-11-14', '2026-11-15', '2026-11-16');
    $of = fn (TrafficVisit $visit): array => array_values(AnalyticsMoment::query()->where('step', AnalyticsStep::CameBack)->where('visit_id', $visit->id)->orderBy('happened_at')->pluck('happened_at')->map(fn (int $at): string => gmdate('d H:i', $at))->all());

    expect($of($second))->toBe(['17 09:00'])->and($of($first))->toBe([]);

    // A goal the older play was credited with says nothing of the browser.
    $round('older', '18 08:50', GameEventType::GoalReached);
    feedRuns('ann', '18 09:00:00');
    writeMoments('2026-11-14', '2026-11-15', '2026-11-16');
    expect($of($first))->toBe(['18 09:00']);
});

it('goes with its click', function () {
    $click = heldClick();
    feedRuns('ann', '16 09:00:00');
    $click->delete();

    expect(TrafficVisitStay::query()->exists())->toBeFalse();
});
