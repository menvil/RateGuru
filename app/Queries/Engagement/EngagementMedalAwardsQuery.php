<?php

namespace App\Queries\Engagement;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\UserRole;
use App\Models\EngagementMedalAward;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many members have each medal now (Engagement → Medals): a medal taken
 * back is not had, and an account no longer a member's — made staff, deleted —
 * is not counted, as the members a share is of are not. A COUNT of distinct
 * members grouped by medal — or by tier, for one medal in tiers — in one read,
 * without hydrating an award.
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
        return self::held()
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
        return self::held()->where('medal_id', $medalId)->distinct()->count('user_id');
    }

    /**
     * The members who have each tier of a medal, by tier; a tier nobody has is left out.
     *
     * @return array<int, int>
     */
    public function membersByTier(int $medalId): array
    {
        return self::held()
            ->where('medal_id', $medalId)
            ->select('tier')
            ->selectRaw('COUNT(DISTINCT user_id) AS members')
            ->groupBy('tier')
            ->orderBy('tier')
            ->get()
            ->mapWithKeys(fn (EngagementMedalAward $row): array => [(int) $row->tier => (int) $row->getAttribute('members')])
            ->all();
    }

    /** @return Builder<EngagementMedalAward> the awards members hold: not taken back, of accounts still members' */
    private static function held(): Builder
    {
        return EngagementMedalAward::query()
            ->whereNull('revoked_at')
            ->whereIn('user_id', User::query()->select('id')->where('role', UserRole::User->value)->whereNull('anonymized_at'));
    }
}
