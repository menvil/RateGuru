<?php

use App\Models\TrafficSource;
use App\Queries\Analytics\FunnelSpendQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the paid clicks of who enters a funnel cost: every click of the
 * audience on the days of the period, and how much of that is an estimate,
 * both of the very same clicks.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    $this->period = AnalyticsPeriod::read(null, '2026-11-10', '2026-11-12', CarbonImmutable::now(), 400, 93);
    $this->source = TrafficSource::factory()->create();
    $this->paid = ['source_id' => $this->source->id, 'source_key' => 'paid:'.$this->source->id];
    $this->audience = FunnelAudience::fromArray(['source' => 'paid:'.$this->source->id]);
});

it('sums what the clicks cost and how much of it is an estimate, in one statement', function () {
    $other = TrafficSource::factory()->create();
    analyticsVisit('known', ['network_day' => '2026-11-10', ...$this->paid, 'spend' => '0.25']);
    analyticsVisit('page never ran', ['network_day' => '2026-11-12', ...$this->paid, 'opened_at' => null, 'spend' => '1.10', 'spend_estimated' => true]);
    analyticsVisit('another day', ['network_day' => '2026-11-13', ...$this->paid, 'spend' => '4.00']);
    analyticsVisit('another source', ['network_day' => '2026-11-11', 'source_id' => $other->id, 'source_key' => 'paid:'.$other->id, 'spend' => '8.00', 'spend_estimated' => true]);
    fillAnalyticsRollup();
    DB::enableQueryLog();

    $spent = app(FunnelSpendQuery::class)->of($this->audience, $this->period);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and((float) $spent['spend'])->toBe(1.35)
        ->and((float) $spent['estimated'])->toBe(1.1);
});

it('is nothing without a click, and unknown of a funnel not everyone was paid for', function () {
    $none = app(FunnelSpendQuery::class)->of($this->audience, $this->period);

    expect([(float) $none['spend'], (float) $none['estimated']])->toBe([0.0, 0.0])
        ->and(app(FunnelSpendQuery::class)->of(FunnelAudience::fromArray([]), $this->period))->toBeNull();
});
