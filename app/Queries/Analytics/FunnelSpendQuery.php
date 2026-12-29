<?php

namespace App\Queries\Analytics;

use App\Models\AnalyticsVisit;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Traffic\Money\TrafficMoney;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the paid clicks of who enters a funnel cost in a period: every click
 * of the audience on its days, its page run or not, as Traffic sources
 * counts spend. What a network reported that no click took is no person's,
 * and left out. Reads only.
 */
final class FunnelSpendQuery
{
    /** @return array{spend: string, estimated: string}|null how much, and how much of it is an estimate; null unless everyone who enters was paid for */
    public function of(FunnelAudience $audience, AnalyticsPeriod $period): ?array
    {
        if (! $audience->isPaid()) {
            return null;
        }

        $clicks = fn (): Builder => $audience->narrow(AnalyticsVisit::query()->from('analytics_visits as v'), 'v')
            ->whereBetween('v.network_day', [$period->fromDay, $period->toDay])
            ->whereNotNull('v.source_id');

        // Each click in one of the two sums alone, so an estimate that changes between them is never more than the whole.
        $known = TrafficMoney::of($clicks()->where('v.spend_estimated', false)->sum('v.spend'));
        $estimated = TrafficMoney::of($clicks()->where('v.spend_estimated', true)->sum('v.spend'));

        return ['spend' => TrafficMoney::stored($known->plus($estimated)), 'estimated' => TrafficMoney::stored($estimated)];
    }
}
