<?php

namespace App\Filament\Pages\Analytics;

use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Support\Analytics\AnalyticsFilter;

/**
 * Analytics → Funnels: the funnels administrators built and the goals among
 * them, the site's own goals after them, each with how many entered and got
 * to its end in the page's period (FunnelList); and the editor of one over
 * them (FunnelEditor). Each has filters of its own — who enters — so the
 * page's device, source and campaign don't apply. Both are components of
 * their own, so this only says which funnel is being built.
 */
final class FunnelsTab implements AnalyticsTab
{
    /** @return array<string, mixed> */
    public function data(GrowthAnalyticsPage $page, AnalyticsFilter $filter): array
    {
        $period = $filter->period;

        return [
            'period' => $period->isCustom() ? '' : $period->preset,
            'from' => $period->isCustom() ? $period->fromDay : '',
            'to' => $period->isCustom() ? $period->toDay : '',
            'only' => (string) $page->only,
            'building' => self::canBuild((string) $page->build) ? (string) $page->build : '',
        ];
    }

    /** Whether there is what the address asks to edit or copy: nothing opens for a funnel deleted since, nor for editing a goal of the site's own. */
    private static function canBuild(string $build): bool
    {
        if (preg_match('/^(copy-)?(\d+)$/D', $build, $of) !== 1) {
            return $build !== '';
        }

        $funnel = Funnel::query()->find((int) $of[2]);

        return $funnel !== null && ($of[1] !== '' || $funnel->built_in === null) && rescue(fn () => $funnel->counts(), null, false) !== null;
    }
}
