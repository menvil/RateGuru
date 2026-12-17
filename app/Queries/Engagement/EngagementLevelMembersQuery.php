<?php

namespace App\Queries\Engagement;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\UserRole;
use App\Models\EngagementProfile;
use App\Models\User;

/**
 * How many members with XP are at each site level (Engagement → Levels and
 * XP): a COUNT grouped by level over the profiles with more than 0 XP of the
 * accounts that are members now, in one read, without hydrating a profile.
 */
final class EngagementLevelMembersQuery implements RawSqlPersistenceBoundary
{
    /**
     * The members with XP at each level they are at, lowest level first; a level nobody is at is left out.
     *
     * @return array<int, int>
     */
    public function byLevel(): array
    {
        return EngagementProfile::query()
            ->where('xp', '>', 0)
            // Members only, as they are now: an account made a translator or staff keeps its profile, not its place here.
            ->whereIn('user_id', User::query()->select('id')->where('role', UserRole::User->value)->whereNull('anonymized_at'))
            ->select('level')
            ->selectRaw('COUNT(*) AS members')
            ->groupBy('level')
            ->orderBy('level')
            ->get()
            ->mapWithKeys(fn (EngagementProfile $row): array => [(int) $row->level => (int) $row->getAttribute('members')])
            ->all();
    }
}
