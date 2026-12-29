<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\AnalyticsVisit;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Traffic\Money\TrafficMoney;

/**
 * What the paid clicks of who enters a funnel cost in a period: every click
 * of the audience on its days, its page run or not, as Traffic sources
 * counts spend. What a network reported that no click took is no person's,
 * and left out. Reads only.
 */
final class FunnelSpendQuery implements RawSqlPersistenceBoundary
{
    /** @return array{spend: string, estimated: string}|null how much, and how much of it is an estimate; null unless everyone who enters was paid for */
    public function of(FunnelAudience $audience, AnalyticsPeriod $period): ?array
    {
        if (! $audience->isPaid()) {
            return null;
        }

        // Both in one statement: a click whose estimate is settled meanwhile is in the whole once.
        $sums = $audience->narrow(AnalyticsVisit::query()->from('analytics_visits as v'), 'v')
            ->whereBetween('v.network_day', [$period->fromDay, $period->toDay])
            ->whereNotNull('v.source_id')
            ->toBase()
            ->selectRaw('SUM(v.spend) AS spend, SUM(CASE WHEN v.spend_estimated = ? THEN v.spend END) AS estimated', [true])
            ->first();

        return ['spend' => TrafficMoney::stored(TrafficMoney::of($sums->spend ?? 0)), 'estimated' => TrafficMoney::stored(TrafficMoney::of($sums->estimated ?? 0))];
    }
}
