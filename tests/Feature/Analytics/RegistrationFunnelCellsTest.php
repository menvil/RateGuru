<?php

use App\Actions\Analytics\RefreshAnalyticsVisitsAction;
use App\Models\AnalyticsCell;
use App\Models\AnalyticsFunnelCell;
use App\Models\AnalyticsLandingPostCell;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsRollupState;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Support\Analytics\AnalyticsCellLevel;
use App\Support\Analytics\AnalyticsVisitRow;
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
 * funnel reading the rows meanwhile. The figures themselves are compared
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

    // ann's step on a visit whose page never ran gave her a number on that day, before the day her page ran.
    expect($pid('ann'))->toBeGreaterThan(0)
        ->and($people('analytics_funnel_cells', $day->id, 'signed_up'))->toBe([$pid('ann')])
        ->and($people('analytics_funnel_cells', $day->id, 'signup_submitted'))->toBe([$pid('ann')])
        ->and($people('analytics_funnel_cells', $day->id, 'auth_opened'))->toBe([])
        // The crawler's opener is no one's.
        ->and($triggers->pluck('auth_trigger')->all())->toBe(['game_form', 'header_login'])
        ->and($people('analytics_funnel_cells', $triggers->firstWhere('auth_trigger', 'header_login')->id, 'auth_opened'))->toBe([$pid('dan')])
        ->and($people('analytics_funnel_cells', $refusals->id, 'signup_refused'))->toBe([$pid('bob')])
        // Only new visitors, no crawler, landed: bob on a post; the member and the crawler not at all.
        ->and(AnalyticsLandingPostCell::query()->get(['network_day', 'device', 'landing_key', 'landing_post_id'])->toArray())->toBe([['network_day' => '2026-11-15', 'device' => 'desktop', 'landing_key' => 'posts.show', 'landing_post_id' => 42]])
        ->and($people('analytics_cells', $device->id, 'landed'))->toBe([$pid('cat')])
        // A day of no visit has no cell of steps.
        ->and(AnalyticsFunnelCell::query()->where('network_day', '2026-11-17')->exists())->toBeFalse();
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
