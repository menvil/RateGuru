<?php

namespace App\Queries\Engagement;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\EngagementMedalAward;

/**
 * How many members have each medal now (Engagement → Medals): a medal taken
 * back is not had. A COUNT of distinct members grouped by medal — or by tier,
 * for one medal in tiers — in one read, without hydrating an award.
 */
final class EngagementMedalAwardsQuery implements RawSqlPersistenceBoundary
{
    /**
     * The members who have each medal, any tier or period of it, by medal id in order; a medal nobody has is left
     * out.
     *
     * @return array<int, int>
     */
    public function membersByMedal(): array
    {
        return EngagementMedalAward::query()
            ->whereNull('revoked_at')
            ->select('medal_id')
            ->selectRaw('COUNT(DISTINCT user_id) AS members')
            ->groupBy('medal_id')
            ->orderBy('medal_id')
            ->get()
            ->mapWithKeys(fn (EngagementMedalAward $row): array => [(int) $row->medal_id => (int) $row->getAttribute('members')])
            ->all();
    }

    /** The members who have a medal, any tier or period of it. */
    public function membersOf(int $medalId): int
    {
        return EngagementMedalAward::query()->where('medal_id', $medalId)->whereNull('revoked_at')->distinct()->count('user_id');
    }

    /**
     * The members who have each tier of a medal, by tier; a tier nobody has is left out.
     *
     * @return array<int, int>
     */
    public function membersByTier(int $medalId): array
    {
        return EngagementMedalAward::query()
            ->where('medal_id', $medalId)
            ->whereNull('revoked_at')
            ->select('tier')
            ->selectRaw('COUNT(DISTINCT user_id) AS members')
            ->groupBy('tier')
            ->orderBy('tier')
            ->get()
            ->mapWithKeys(fn (EngagementMedalAward $row): array => [(int) $row->tier => (int) $row->getAttribute('members')])
            ->all();
    }
}
