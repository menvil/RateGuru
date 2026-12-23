<?php

use App\Actions\Analytics\RefreshAnalyticsVisitsAction;
use App\Enums\TrafficDevice;
use App\Models\AnalyticsCell;
use App\Models\AnalyticsFunnelCell;
use App\Models\AnalyticsLandingPostCell;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsRollupState;
use App\Models\AnalyticsVisit;
use App\Models\TrafficVisit;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\RegistrationFunnelQuery;
use App\Support\Analytics\AnalyticsCellLevel;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\AnalyticsVisitRow;
use App\Support\Analytics\FunnelLanding;
use App\Support\Traffic\Capture\BotSignals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * The registration funnel from the cells of each day's people, where they are
 * kept — PostgreSQL with the roaringbitmap extension: each cell keeps the
 * people the funnel counts, each day the people of its visits no crawler made
 * who took each step — whole, by what opened the dialog and by the reasons
 * refused — and the people of each post landed on. A funnel or a list of the
 * posts landed on that fits them reads them and no row; one that doesn't, a
 * period cut short and the cells not read for the funnel read the rows. The
 * days written before the steps were kept get them on the refresh, the
 * funnel reading the rows meanwhile — and so do every day's once a release
 * that writes no steps has brought the rows up to date, after a code-only
 * rollback. The figures themselves are compared
 * with the rows' in tests/Feature/Queries/RegistrationFunnelQueryTest.php.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 12:00:00'));

    if (! app(AnalyticsRollupGate::class)->cellsKept()) {
        $this->markTestSkipped('The cells are kept only on PostgreSQL with the roaringbitmap extension.');
    }
});

/** Three days of new visitors landing on the feed, a post and a game, the steps they took on visits of their own and others', a member and a crawler. */
function registrationFunnelFixture(): void
{
    // A sign-up sent the day before landing, on a paid click whose page never ran.
    analyticsVisit('ann', ['network_day' => '2026-11-14', 'arrived_at' => '2026-11-14 10:00:00', 'opened_at' => null, 'signup_submitted_at' => '2026-11-14 10:02:00', 'signup_at' => '2026-11-14 10:02:00']);
    analyticsVisit('ann', ['network_day' => '2026-11-15', 'arrived_at' => '2026-11-15 10:00:00', 'landing_key' => 'feed', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'header_signup', 'register_form_at' => '2026-11-15 10:01:00']);
    analyticsVisit('bob', ['network_day' => '2026-11-15', 'arrived_at' => '2026-11-15 10:00:00', 'landing_key' => 'posts.show', 'landing_post_id' => 42, 'device' => 'desktop', 'source_key' => 'reddit:organic', 'auth_opened_at' => '2026-11-15 10:01:00', 'auth_trigger' => 'vote', 'register_form_at' => '2026-11-15 10:01:00', 'signup_submitted_at' => '2026-11-15 10:02:00', 'signup_refused_at' => '2026-11-15 10:02:00', 'signup_refusals' => 5]);
    analyticsVisit('cat', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'games.play:3', 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'game_form', 'social_started_at' => '2026-11-16 10:01:30', 'signup_at' => '2026-11-16 10:02:00', 'account_at' => '2026-11-16 10:02:00']);
    // A member, and a crawler.
    analyticsVisit('dan', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'feed', 'known' => true, 'known_reason' => 'browser', 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'header_login']);
    analyticsVisit('eve', ['network_day' => '2026-11-16', 'arrived_at' => '2026-11-16 10:00:00', 'landing_key' => 'posts.show', 'landing_post_id' => 42, 'bot_flags' => BotSignals::CRAWLER, 'auth_opened_at' => '2026-11-16 10:01:00', 'auth_trigger' => 'vote']);
}

it('writes each day’s registration steps of the visits no crawler made — whole, by opener and by the reasons refused — and the people of each post landed on', function () {
    registrationFunnelFixture();
    fillAnalyticsRollup();
    $pid = fn (string $browser): int => (int) AnalyticsPid::query()->where('visitor_key', AnalyticsVisitRow::key(hash('sha256', $browser)))->value('pid');
    // The numbers a cell's set holds, in order.
    $people = fn (string $table, int $id, string $set): array => array_map('intval', array_filter(explode(',', trim((string) (DB::table($table)->where('id', $id)->selectRaw("rb_to_array({$set}::roaringbitmap)::text AS people")->value('people') ?? '{}'), '{}')), 'strlen'));

    $day = AnalyticsFunnelCell::query()->where('level', AnalyticsFunnelCell::DAY)->where('network_day', '2026-11-14')->sole();
    $triggers = AnalyticsFunnelCell::query()->where('level', AnalyticsFunnelCell::TRIGGER)->where('network_day', '2026-11-16')->whereNotNull('auth_trigger')->orderBy('auth_trigger')->get();
    $refusals = AnalyticsFunnelCell::query()->where('level', AnalyticsFunnelCell::REFUSALS)->where('network_day', '2026-11-15')->where('signup_refusals', 5)->sole();
    $device = AnalyticsCell::query()->where('level', AnalyticsCellLevel::Device->value)->where('network_day', '2026-11-16')->sole();
    $unread = ['register_form', 'signup_submitted', 'social_started', 'signed_up', 'account', 'activated', 'post_viewed', 'voted'];
    $anyOf = fn (array $sets): Closure => function ($cell) use ($sets): void {
        foreach ($sets as $set) {
            $cell->orWhereNotNull($set);
        }
    };

    // ann's step on a visit whose page never ran gave her a number on that day, before the day her page ran.
    expect($pid('ann'))->toBeGreaterThan(0)
        ->and($people('analytics_funnel_cells', $day->id, 'signed_up'))->toBe([$pid('ann')])
        ->and($people('analytics_funnel_cells', $day->id, 'signup_submitted'))->toBe([$pid('ann')])
        ->and($people('analytics_funnel_cells', $day->id, 'auth_opened'))->toBe([])
        // The crawler's opener is no one's.
        ->and($triggers->pluck('auth_trigger')->all())->toBe(['game_form', 'header_login'])
        ->and($people('analytics_funnel_cells', $triggers->firstWhere('auth_trigger', 'header_login')->id, 'auth_opened'))->toBe([$pid('dan')])
        ->and($people('analytics_funnel_cells', $refusals->id, 'signup_refused'))->toBe([$pid('bob')])
        // A level split by the opener keeps only who opened the dialog, one split by the reasons only who was refused: all they are read for.
        ->and(AnalyticsFunnelCell::query()->where('level', AnalyticsFunnelCell::TRIGGER)->where($anyOf([...$unread, 'signup_refused']))->exists())->toBeFalse()
        ->and(AnalyticsFunnelCell::query()->where('level', AnalyticsFunnelCell::REFUSALS)->where($anyOf([...$unread, 'auth_opened']))->exists())->toBeFalse()
        // Only new visitors, no crawler, landed: bob on a post; the member and the crawler not at all.
        ->and(AnalyticsLandingPostCell::query()->get(['network_day', 'device', 'landing_key', 'landing_post_id'])->toArray())->toBe([['network_day' => '2026-11-15', 'device' => 'desktop', 'landing_key' => 'posts.show', 'landing_post_id' => 42]])
        ->and($people('analytics_cells', $device->id, 'landed'))->toBe([$pid('cat')])
        // A day of no visit has no cell of steps.
        ->and(AnalyticsFunnelCell::query()->where('network_day', '2026-11-17')->exists())->toBeFalse();
});

it('reads the cells, never the rows, for a funnel and the posts landed on that fit them', function () {
    registrationFunnelFixture();
    fillAnalyticsRollup();
    $query = app(RegistrationFunnelQuery::class);
    $week = analyticsFilter('7d');
    $reads = [
        'anywhere' => fn () => $query->read($week, FunnelLanding::any()),
        'a device' => fn () => $query->read(analyticsFilter('7d', TrafficDevice::Desktop), FunnelLanding::any()),
        'a source and a campaign' => fn () => $query->read(analyticsFilter('7d', null, 'reddit:organic', 'tag:spring'), FunnelLanding::any()),
        'the home feed' => fn () => $query->read($week, FunnelLanding::feed()),
        'any post on a device' => fn () => $query->read(analyticsFilter('7d', TrafficDevice::Mobile), FunnelLanding::anyPost()),
        'other pages' => fn () => $query->read($week, FunnelLanding::other()),
        'one post' => fn () => $query->read($week, FunnelLanding::post(42)),
        'one post on a device' => fn () => $query->read(analyticsFilter('7d', TrafficDevice::Desktop), FunnelLanding::post(42)),
        'the posts landed on' => fn () => $query->landingPosts($week, 12),
        'the posts landed on on a device' => fn () => $query->landingPosts(analyticsFilter('7d', TrafficDevice::Desktop), 12),
    ];

    foreach ($reads as $read => $call) {
        $tables = analyticsTablesRead($call);

        expect(in_array('analytics_visits', $tables, true))->toBeFalse("{$read} reads no row of the visits")
            ->and(in_array('analytics_funnel_cells', $tables, true) || $read === 'the posts landed on' || $read === 'the posts landed on on a device')->toBeTrue("{$read} reads the cells of the steps")
            ->and(array_intersect($tables, ['analytics_cells', 'analytics_landing_post_cells']))->not->toBe([], "{$read} reads the cells");
    }

    expect(analyticsTablesRead($reads['one post']))->toContain('analytics_landing_post_cells')->toContain('analytics_funnel_cells');
});

it('reads the rows for a filter or a landing no cell holds, for a period cut short, and while the cells aren’t read for the funnel', function () {
    registrationFunnelFixture();
    fillAnalyticsRollup();
    $week = analyticsFilter('7d');
    $rows = function (Closure $call, string $read): void {
        $tables = analyticsTablesRead($call);

        expect(in_array('analytics_visits', $tables, true))->toBeTrue("{$read} reads the rows")
            ->and(array_intersect($tables, ['analytics_cells', 'analytics_funnel_cells', 'analytics_landing_post_cells']))->toBe([], "{$read} reads no cell");
    };

    $rows(fn () => app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d', null, AnalyticsSource::DIRECT), FunnelLanding::feed()), 'a source with a landing');
    $rows(fn () => app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d', null, AnalyticsSource::DIRECT), FunnelLanding::post(42)), 'a source with a post');
    $rows(fn () => app(RegistrationFunnelQuery::class)->landingPosts(analyticsFilter('7d', null, 'reddit:organic'), 12), 'the posts landed on from a source');

    // Yesterday as far into it as today has gone: a day cut short.
    $soFar = analyticsFilter('today')->previous();
    expect($soFar?->countsWholeDays())->toBeFalse();
    $rows(fn () => app(RegistrationFunnelQuery::class)->read($soFar, FunnelLanding::any()), 'a day cut short');

    config(['analytics.rollup.funnel_cells' => false]);
    $rows(fn () => app(RegistrationFunnelQuery::class)->read($week, FunnelLanding::any()), 'the funnel’s cells switched off');

    config(['analytics.rollup.funnel_cells' => true, 'analytics.rollup.cells' => false]);
    $rows(fn () => app(RegistrationFunnelQuery::class)->read($week, FunnelLanding::any()), 'every cell switched off');

    config(['analytics.rollup.cells' => true]);
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['funnel_cells_filled_at' => null]);
    $rows(fn () => app(RegistrationFunnelQuery::class)->read($week, FunnelLanding::any()), 'the steps not filled yet');
});

it('writes every day’s cells again once they are filled until each has its registration steps, the earliest first, the funnel reading the rows meanwhile', function () {
    registrationFunnelFixture();
    fillAnalyticsRollup();
    $expected = serialize(app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any()));

    // As the cells were before the steps were kept.
    AnalyticsFunnelCell::query()->delete();
    AnalyticsLandingPostCell::query()->delete();
    AnalyticsCell::query()->update(['landed' => null]);
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['funnel_cells_through' => null, 'funnel_cells_filled_at' => null]);
    app()->forgetScopedInstances();

    expect(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeFalse()
        ->and(serialize(app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any())))->toBe($expected);

    // No time left: the days that still change are read, and no day's steps written.
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) - 1);

    expect(AnalyticsRollupState::current())->funnel_cells_through->toBeNull()->funnel_cells_filled_at->toBeNull();

    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 30);
    app()->forgetScopedInstances();

    expect(AnalyticsRollupState::current())->funnel_cells_through->toBe('2026-11-19')->funnel_cells_filled_at->not->toBeNull()
        ->and(AnalyticsFunnelCell::query()->distinct()->orderBy('network_day')->pluck('network_day')->all())->toBe(['2026-11-14', '2026-11-15', '2026-11-16'])
        ->and(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeTrue()
        ->and(analyticsTablesRead(fn () => app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any())))->not->toContain('analytics_visits')
        ->and(serialize(app(RegistrationFunnelQuery::class)->read(analyticsFilter('7d'), FunnelLanding::any())))->toBe($expected);
});

it('counts the registration steps filled with the cells while they were as far as the cells, and otherwise writes every day again for them', function () {
    registrationFunnelFixture();
    $refresh = app(RefreshAnalyticsVisitsAction::class);

    // From nothing, the cells and the steps fill together.
    $refresh->handle(microtime(true) + 30);

    expect(AnalyticsRollupState::current())->cells_filled_at->not->toBeNull()->funnel_cells_filled_at->not->toBeNull()
        ->and(AnalyticsRollupState::current()->funnel_cells_through)->toBe(AnalyticsRollupState::current()->cells_through);

    // A first fill of the cells about to end, the steps as far: both count as filled, no day written again.
    AnalyticsFunnelCell::query()->where('network_day', '2026-11-14')->delete();
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['cells_through' => '2026-11-19', 'cells_filled_at' => null, 'funnel_cells_through' => '2026-11-19', 'funnel_cells_filled_at' => null]);
    $refresh->handle(microtime(true) + 30);

    expect(AnalyticsRollupState::current())->cells_filled_at->not->toBeNull()->funnel_cells_filled_at->not->toBeNull()
        ->and(AnalyticsFunnelCell::query()->where('network_day', '2026-11-14')->exists())->toBeFalse();

    // The same, but the cells were written before the steps were kept: every day is written again for them, from the first.
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['cells_through' => '2026-11-19', 'cells_filled_at' => null, 'funnel_cells_through' => null, 'funnel_cells_filled_at' => null]);
    $refresh->handle(microtime(true) + 30);

    expect(AnalyticsRollupState::current())->cells_filled_at->not->toBeNull()->funnel_cells_filled_at->not->toBeNull()->funnel_cells_through->toBe('2026-11-19')
        ->and(AnalyticsFunnelCell::query()->where('network_day', '2026-11-14')->exists())->toBeTrue();
});

it('reads the rows the moment a release that writes no registration steps brings the rows up to date, and the cells again once the next run here has written every day again', function () {
    registrationFunnelFixture();
    fillAnalyticsRollup();
    $week = analyticsFilter('7d');

    expect(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeTrue()
        ->and(app(RegistrationFunnelQuery::class)->landingPosts($week, 12))->toBe([42 => 1]);

    // A minute on, the release before runs, as after a code-only rollback. Its purge lets go of the post bob's session landed on
    // and its refresh writes his row and his day's cells again — those without the people the funnel counts — and takes back
    // ann's sign-up of the 14th on her row; the funnel's own cells it leaves as they were. It stamps only its own moment.
    $this->travel(1)->minutes();
    $bob = TrafficVisit::query()->where('visitor_hash', hash('sha256', 'bob'))->sole();
    $bob->forceFill(['landing_post_id' => null])->save();
    AnalyticsVisit::query()->whereKey($bob->id)->update(['landing_post_id' => null]);
    $ann = TrafficVisit::query()->where('visitor_hash', hash('sha256', 'ann'))->where('network_day', '2026-11-14')->sole();
    $ann->forceFill(['signup_at' => null, 'signup_submitted_at' => null])->save();
    AnalyticsVisit::query()->whereKey($ann->id)->update(['signed_up' => false, 'signup_at' => null, 'signup_submitted' => false]);
    AnalyticsCell::query()->where('network_day', '2026-11-15')->update(['landed' => null]);
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['refreshed_at' => now()]);

    $readsRows = fn (Closure $call): bool => in_array('analytics_visits', analyticsTablesRead($call), true);
    $funnel = fn (): string => serialize(app(RegistrationFunnelQuery::class)->read($week, FunnelLanding::any()));

    app()->forgetScopedInstances();
    expect(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeFalse()
        ->and($readsRows(fn () => app(RegistrationFunnelQuery::class)->read($week, FunnelLanding::any())))->toBeTrue()
        ->and($readsRows(fn () => app(RegistrationFunnelQuery::class)->landingPosts($week, 12)))->toBeTrue()
        ->and(app(RegistrationFunnelQuery::class)->landingPosts($week, 12))->toBe([]);

    $fromRows = $funnel();

    // The next run here finds the moments apart: it writes every day again, the funnel cells and the posts landed on with them.
    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 30);
    app()->forgetScopedInstances();
    $state = AnalyticsRollupState::current();

    expect($state->funnel_refreshed_at?->toDateTimeString())->toBe($state->refreshed_at?->toDateTimeString())
        ->and($state->funnel_cells_filled_at?->toDateTimeString())->toBe('2026-11-18 12:01:00')
        ->and(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeTrue()
        ->and($readsRows(fn () => app(RegistrationFunnelQuery::class)->read($week, FunnelLanding::any())))->toBeFalse()
        ->and($funnel())->toBe($fromRows)
        ->and(app(RegistrationFunnelQuery::class)->landingPosts($week, 12))->toBe([])
        ->and(AnalyticsLandingPostCell::query()->where('landing_post_id', 42)->exists())->toBeFalse();
});

it('writes the registration steps of every day once on the first deploy, and never again while the runs are its own', function () {
    registrationFunnelFixture();
    fillAnalyticsRollup();
    $refresh = app(RefreshAnalyticsVisitsAction::class);

    // As the first deploy finds them: the cells filled, the steps neither written nor stamped.
    AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID)->update(['funnel_cells_through' => null, 'funnel_cells_filled_at' => null, 'funnel_refreshed_at' => null]);
    $refresh->handle(microtime(true) + 30);
    $filled = AnalyticsRollupState::current()->funnel_cells_filled_at?->toDateTimeString();

    expect($filled)->toBe('2026-11-18 12:00:00');

    // Two more runs, a minute apart: the moments agree, so no day is written again for the steps.
    foreach ([1, 2] as $minute) {
        $this->travel(1)->minutes();
        $refresh->handle(microtime(true) + 30);
        $state = AnalyticsRollupState::current();

        expect($state->funnel_cells_filled_at?->toDateTimeString())->toBe($filled, "run {$minute} wrote every day again")
            ->and($state->funnel_refreshed_at?->toDateTimeString())->toBe(now()->toDateTimeString())
            ->and($state->refreshed_at?->toDateTimeString())->toBe(now()->toDateTimeString());
    }

    app()->forgetScopedInstances();
    expect(app(AnalyticsRollupGate::class)->readsFunnelCells())->toBeTrue();
});
