<?php

namespace App\Actions\Engagement;

use App\Enums\UserRole;
use App\Models\EngagementStreak;
use App\Models\User;
use App\Notifications\StreakAtRiskNotification;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementOnSite;
use App\Support\Engagement\StreakSettings;
use App\Support\Engagement\StreakTracker;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * The streaks' own times (docs/architecture/engagement.md, "Streaks"): the
 * freezes given each Monday, up to the most a member holds; and the evening
 * reminder — at the hour the rules say, in the member's own time, to a member
 * whose streak counted yesterday and not yet today, once that day, while
 * members see Engagement.
 */
final class RunStreaksAction
{
    private const int AT_A_TIME = 500;

    /**
     * The week's freezes, once a week a member: run every day, it gives them on its first run of the week — a run
     * missed is made up the day after — and a run asked again that week gives none.
     *
     * @return int the members given freezes
     */
    public function giveWeeklyFreezes(?CarbonImmutable $now = null): int
    {
        $settings = StreakSettings::current();
        $week = ($now ?? CarbonImmutable::now())->utc()->format('o-\\wW');

        if ($settings->freeEachWeek === 0) {
            return 0;
        }

        // Two statements, each on the freezes as they are when it runs, so a freeze spent meanwhile is never given
        // back: first those within the week's freezes of the most are filled to it, then the rest are given the week's
        // — in that order, or a member just given them would be filled again. Each marks the week given.
        $room = $settings->mostFreezes - $settings->freeEachWeek;
        $notThisWeek = fn ($query) => $query->whereNull('freezes_week')->orWhere('freezes_week', '!=', $week);

        $given = EngagementStreak::query()->where($notThisWeek)->where('freezes', '>', $room)->where('freezes', '<', $settings->mostFreezes)
            ->update(['freezes' => $settings->mostFreezes, 'freezes_week' => $week, 'updated_at' => now()])
            + EngagementStreak::query()->where($notThisWeek)->where('freezes', '<=', $room)
                ->increment('freezes', $settings->freeEachWeek, ['freezes_week' => $week, 'updated_at' => now()]);

        // Those holding the most already had their week too: one spent later this week is not given back by a run again.
        // Only those: a streak begun between the statements above, holding fewer, is given its week by the next run.
        EngagementStreak::query()->where($notThisWeek)->where('freezes', '>=', $settings->mostFreezes)->update(['freezes_week' => $week]);

        return $given;
    }

    /**
     * The reminders of a day gone by, out of the bell: each said the streak ends at a midnight that has passed. Each
     * read against its member's own day — never one told for today — whether reminders are on now or not.
     *
     * @return int the reminders taken out
     */
    public function forgetPastReminders(CarbonImmutable $now): int
    {
        $gone = 0;

        DatabaseNotification::query()->where('type', StreakAtRiskNotification::class)->where('notifiable_type', (new User)->getMorphClass())
            ->chunkById(self::AT_A_TIME, function ($notices) use ($now, &$gone): void {
                $users = User::query()->whereKey($notices->pluck('notifiable_id')->unique()->all())->get(['id', 'timezone', 'visit_country', 'signup_country'])->keyBy('id');
                $past = $notices->filter(function (DatabaseNotification $notice) use ($users, $now): bool {
                    $user = $users->get($notice->notifiable_id);
                    $day = $notice->data['day'] ?? null;

                    return $user === null || ! is_string($day) || $day < EngagementDay::forUser($user, $now);
                })->modelKeys();

                $gone += $past === [] ? 0 : DatabaseNotification::query()->whereKey($past)->delete();
            });

        return $gone;
    }

    /** @return int the members reminded */
    public function remind(CarbonImmutable $now): int
    {
        $settings = StreakSettings::current();

        if (! $settings->remind || ! app(EngagementOnSite::class)->isOn()) {
            return 0;
        }

        $reminded = 0;
        // A streak still standing: its last day within the most freezes a member holds — held past the most when it was
        // lowered — and a day either side.
        $most = max($settings->mostFreezes, (int) EngagementStreak::query()->max('freezes'));
        $since = $now->utc()->subDays($most + 2)->format('Y-m-d');

        EngagementStreak::query()->where('current', '>', 0)->where('last_day', '>=', $since)->orderBy('user_id')->chunkById(self::AT_A_TIME, function ($streaks) use ($now, $settings, &$reminded): void {
            $users = User::query()->whereKey($streaks->pluck('user_id'))->where('role', UserRole::User->value)->whereNull('anonymized_at')->get()->keyBy('id');

            foreach ($streaks as $streak) {
                $user = $users->get($streak->user_id);

                if ($user !== null && $this->due($streak, $user, $now, $settings)) {
                    $reminded += $this->tell($streak, $user, $now) ? 1 : 0;
                }
            }
        }, 'user_id');

        return $reminded;
    }

    /**
     * Due: the member's evening has come, and the streak ends at midnight unless they act today — the days missed by
     * then one more than the freezes they hold — and they were not told today.
     */
    private function due(EngagementStreak $streak, User $user, CarbonImmutable $now, StreakSettings $settings): bool
    {
        $today = EngagementDay::forUser($user, $now);
        $local = $now->setTimezone(EngagementDay::zoneOf($user));

        return $streak->last_day !== null
            && StreakTracker::daysBetween($streak->last_day, $today) === $streak->freezes + 1
            && $streak->reminded_day !== $today
            && $local->format('H:i') >= $settings->remindAt;
    }

    private function tell(EngagementStreak $streak, User $user, CarbonImmutable $now): bool
    {
        $today = EngagementDay::forUser($user, $now);

        return DB::transaction(function () use ($streak, $user, $today): bool {
            // Not told today, and nothing changed since it was read: a member who acted meanwhile, or was given the
            // week's freezes — so the streak no longer ends at midnight — is not told it does.
            $told = EngagementStreak::query()->whereKey($streak->user_id)->where('last_day', $streak->last_day)->where('freezes', $streak->freezes)
                ->where(fn ($query) => $query->whereNull('reminded_day')->orWhere('reminded_day', '!=', $today))
                ->update(['reminded_day' => $today, 'updated_at' => now()]) === 1;

            // Written with the day it was told for, in the same transaction: a notice that cannot be written takes the
            // day back with it, so the next run tells them.
            if ($told) {
                $user->notify(new StreakAtRiskNotification($streak->current, $today));
            }

            return $told;
        });
    }
}
