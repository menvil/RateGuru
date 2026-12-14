<?php

namespace App\Queries\Engagement;

use App\Enums\EngagementCount;
use App\Enums\EngagementSignal;
use App\Models\EngagementMedal;
use InvalidArgumentException;

/**
 * The streak's milestones (docs/admin/engagement.md, "Streaks"): the medals
 * whose condition counts `streak.day` days in a row, in any of its rows, with
 * the days each asks for — a medal in tiers climbing that row, as the award
 * engine climbs it (EngagementMedal::tierRow()), by its tiers' thresholds; any
 * other by the row's own value. The fewest days first.
 */
final class StreakMilestonesQuery
{
    /** @return list<array{medal: EngagementMedal, days: list<int>}> */
    public function all(): array
    {
        return EngagementMedal::query()->with('tiers')->get()
            ->map(fn (EngagementMedal $medal): ?array => ($days = self::days($medal)) === null ? null : ['medal' => $medal, 'days' => $days])
            ->filter()
            ->sortBy(fn (array $milestone): int => $milestone['days'][0] ?? 0)
            ->values()->all();
    }

    /** @return list<int>|null the days in a row a medal asks for; null for one that counts none */
    private static function days(EngagementMedal $medal): ?array
    {
        try {
            $condition = $medal->parsedCondition();
        } catch (InvalidArgumentException) {
            // A medal whose condition cannot be read is left out here: the medals' own pages say why.
            return null;
        }

        if ($condition === null) {
            return null;
        }

        foreach ($condition->rows as $index => $row) {
            // A row that must not be true asks for no days: "not 7 in a row" is no milestone.
            if ($row->signal !== EngagementSignal::StreakDay || $row->count !== EngagementCount::Streak || $row->not) {
                continue;
            }

            return $medal->type === EngagementMedal::TIERS && EngagementMedal::tierRow($condition) === $index && $medal->tiers->isNotEmpty()
                ? $medal->tiers->sortBy('position')->map(fn ($tier): int => (int) $tier->threshold)->values()->all()
                : [$row->value];
        }

        return null;
    }
}
