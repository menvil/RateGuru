<?php

namespace App\Filament\Pages\Analytics;

use App\Filament\Pages\GrowthAnalyticsPage;
use App\Models\Funnel;
use App\Models\Game;
use App\Support\Analytics\AnalyticsFilter;
use App\Support\Analytics\Funnels\FunnelPeopleChoice;

/**
 * Analytics → Funnels: the funnels administrators built and the goals among
 * them, the site's own goals after them, each with how many entered and got
 * to its end in the page's period (FunnelList); the screen of one, step by
 * step (FunnelScreen), and the people of a step over it (FunnelPeople); and
 * the editor of one over them (FunnelEditor). Each
 * has filters of its own — who enters — so the page's device, source and
 * campaign don't apply. All are components of their own, so this only says
 * which funnel is open, and which is being built.
 */
final class FunnelsTab implements AnalyticsTab
{
    /** @return array<string, mixed> */
    public function data(GrowthAnalyticsPage $page, AnalyticsFilter $filter): array
    {
        $period = $filter->period;
        // One deleted, or that can't be read any more, has no screen: the list says so.
        $readable = fn (string $id): string => $id !== '' && self::counts(Funnel::query()->find((int) $id)) ? $id : '';
        $funnel = $readable((string) $page->funnel);
        $with = $funnel === '' ? '' : $readable((string) $page->with);

        return [
            'period' => $period->isCustom() ? '' : $period->preset,
            'from' => $period->isCustom() ? $period->fromDay : '',
            'to' => $period->isCustom() ? $period->toDay : '',
            'only' => (string) $page->only,
            'funnel' => $funnel,
            'split' => $funnel === '' ? '' : (string) $page->split,
            'with' => $with,
            'traffic' => $with === '' ? '' : (string) $page->traffic,
            'over' => $with !== '' && $page->over === '1',
            'before' => $funnel !== '' && $page->before === '1',
            'inside' => $funnel === '' || $with !== '' ? '' : (string) $page->inside,
            'building' => self::canBuild((string) $page->build) ? (string) $page->build : '',
            'builtFor' => (array) $page->builtFor,
            'people' => $funnel === '' ? [] : FunnelPeopleChoice::read($page->people)?->toArray() ?? [],
            'cameBackFrom' => $page->cameBackFrom,
            'lookedFor' => $page->lookedFor,
        ];
    }

    /** Whether there is what the address asks to edit, copy or build with: nothing opens for a funnel or a game deleted since, nor for editing a goal of the site's own. */
    private static function canBuild(string $build): bool
    {
        if (str_starts_with($build, 'game-')) {
            return Game::query()->whereKey((int) substr($build, 5))->exists();
        }

        if (preg_match('/^(copy-)?(\d+)$/D', $build, $of) !== 1) {
            return $build !== '';
        }

        $funnel = Funnel::query()->find((int) $of[2]);

        return $funnel !== null && ($of[1] !== '' || $funnel->built_in === null) && self::counts($funnel);
    }

    private static function counts(?Funnel $funnel): bool
    {
        return $funnel !== null && rescue(fn () => $funnel->counts(), null, false) !== null;
    }
}
