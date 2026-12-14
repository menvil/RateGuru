<?php

namespace App\Queries\Engagement;

use App\Models\EngagementStreak;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\StreakTracker;
use Carbon\CarbonImmutable;

/**
 * The streaks standing now (docs/admin/engagement.md, "Streaks"): each on its
 * member's own day, as their journey reads it (StreakTracker::standing()) — a
 * member west of UTC still on yesterday, one east already on tomorrow — and
 * the longest of them.
 */
final class StandingStreaksQuery
{
    private const int AT_A_TIME = 1000;

    /** @return array{count: int, longest: int} */
    public function figures(CarbonImmutable $now): array
    {
        // Every member's own day is within a day of UTC's: those that could stand on theirs, read again on it.
        $most = (int) EngagementStreak::query()->max('freezes');
        $since = $now->utc()->subDays($most + 2)->format('Y-m-d');
        $count = 0;
        $longest = 0;

        EngagementStreak::query()->where('current', '>', 0)->where('last_day', '>=', $since)->orderBy('user_id')
            ->chunkById(self::AT_A_TIME, function ($streaks) use ($now, &$count, &$longest): void {
                $users = User::query()->whereKey($streaks->pluck('user_id')->all())->get(['id', 'timezone', 'visit_country', 'signup_country'])->keyBy('id');

                foreach ($streaks as $streak) {
                    $user = $users->get($streak->user_id);
                    $days = $user === null ? 0 : StreakTracker::standing($streak, EngagementDay::forUser($user, $now));

                    if ($days > 0) {
                        $count++;
                        $longest = max($longest, $days);
                    }
                }
            }, 'user_id');

        return ['count' => $count, 'longest' => $longest];
    }
}
