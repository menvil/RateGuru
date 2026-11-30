<?php

use App\Actions\Analytics\RefreshAnalyticsVisitsAction;
use App\Models\AnalyticsDirtyDay;
use App\Models\AnalyticsVisit;
use App\Support\Traffic\Capture\BotSignals;

/*
 * The days Analytics had already read when its rows gained what a visit's
 * signs say are marked as changed, so the refresh reads them again: a visit
 * from a datacenter, read before, counts as one, however old its day.
 */

function analyticsDaysReadAgainMigration(): object
{
    return require database_path('migrations/2026_11_30_100000_mark_analytics_days_read_before_visit_quality.php');
}

it('marks every day already read, and the refresh then counts that day’s datacenter visits', function () {
    $this->travelTo('2026-11-30 12:00:00');
    analyticsVisit('from-a-hosting', ['network_day' => '2026-06-01', 'bot_flags' => BotSignals::DATACENTER]);
    fillAnalyticsRollup();
    // The row as the new columns left it, and nothing marked.
    AnalyticsVisit::query()->update(['datacenter' => false, 'automated' => false]);
    AnalyticsDirtyDay::query()->delete();

    analyticsDaysReadAgainMigration()->up();

    expect(AnalyticsDirtyDay::query()->pluck('day')->all())->toBe(['2026-06-01']);

    app(RefreshAnalyticsVisitsAction::class)->handle(microtime(true) + 30);

    expect(AnalyticsVisit::query()->sole()->datacenter)->toBeTrue()
        ->and(AnalyticsDirtyDay::query()->exists())->toBeFalse();
});

it('marks nothing where Analytics has read no day yet', function () {
    analyticsDaysReadAgainMigration()->up();

    expect(AnalyticsDirtyDay::query()->exists())->toBeFalse();
});
