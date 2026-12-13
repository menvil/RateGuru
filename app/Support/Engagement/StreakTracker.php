<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Models\EngagementFact;
use App\Models\EngagementStreak;
use Carbon\CarbonImmutable;

/**
 * A member's streak, kept as they act (docs/architecture/engagement.md,
 * "Streaks"): the first counted action of one of their days makes it a streak
 * day; the days missed since their last are kept by the freezes they hold — a
 * streak day each, and a frozen one — or, with too few, the streak starts
 * again. Its best is kept, and every week kept in a row gives a freeze, up to
 * the most a member holds. Called as the fact is written, in its transaction,
 * the member's row held.
 */
final readonly class StreakTracker
{
    public function __construct(private RecordEngagementFactAction $facts) {}

    /** A day of the member's counted for their streak, the first time an action it counts is done on it. */
    public function countDay(int $userId, string $localDay, CarbonImmutable $at): void
    {
        // Most counted actions are of a day counted already: read without a lock, nothing to change.
        $known = EngagementStreak::query()->whereKey($userId)->value('last_day');

        if (is_string($known) && $localDay <= $known) {
            return;
        }

        // The row made first if there is none — from the member's streak days so far, the history's included — so two
        // first actions at once wait for each other on it rather than both making it. An upsert: a second one meets the
        // row with its own lock, never two shared locks each waiting to be the one that writes.
        if ($known === null && EngagementStreak::query()->whereKey($userId)->doesntExist()) {
            EngagementStreak::query()->upsert([['user_id' => $userId, ...self::fromHistory($userId, $localDay), 'created_at' => now(), 'updated_at' => now()]], ['user_id'], ['user_id']);
        }

        $streak = EngagementStreak::query()->lockForUpdate()->findOrFail($userId);

        // Counted already, or a day before the last: nothing changes.
        if ($streak->last_day !== null && $localDay <= $streak->last_day) {
            return;
        }

        $settings = StreakSettings::current();
        $missed = $streak->last_day === null ? 0 : self::daysBetween($streak->last_day, $localDay) - 1;
        // The days in a row before this one, where they go on: a freeze is given for each week they reach.
        $was = $streak->current;

        if ($streak->last_day === null || ($missed > 0 && $missed > $streak->freezes)) {
            $streak->current = 1;
            $was = 0;
        } else {
            // Each day missed kept by a freeze: a streak day of its own, and a frozen one.
            for ($day = 1; $day <= $missed; $day++) {
                $frozen = CarbonImmutable::parse($streak->last_day, 'UTC')->addDays($day)->format('Y-m-d');
                $this->facts->writeForMember($userId, EngagementSignal::DayFrozen, EngagementSubject::day($frozen), $at, $frozen);
                $this->facts->writeForMember($userId, EngagementSignal::StreakDay, EngagementSubject::day($frozen), $at, $frozen, 0);
            }

            $streak->freezes -= $missed;
            $streak->current += $missed + 1;
        }

        // A freeze for every week kept in a row, while the member holds fewer than the most — never taking any away.
        if ($settings->freezeEveryWeekKept && intdiv($streak->current, 7) > intdiv($was, 7) && $streak->freezes < $settings->mostFreezes) {
            $streak->freezes++;
        }

        $streak->best = max($streak->best, $streak->current);
        $streak->last_day = $localDay;
        $streak->save();

        $this->facts->writeForMember($userId, EngagementSignal::StreakDay, EngagementSubject::day($localDay), $at, $localDay, 1);
    }

    /**
     * A member's streak read again from all their streak days — a history brought in, or a guest's days claimed, after
     * the row was made: the run ending on their latest, its best kept where it was higher. A member with no row yet
     * gets one from these days on their next counted action.
     */
    public static function rebuild(int $userId): void
    {
        $streak = EngagementStreak::query()->lockForUpdate()->find($userId);

        if ($streak === null) {
            return;
        }

        $read = self::fromHistory($userId, '9999-12-31');

        if ($read['last_day'] === null) {
            return;
        }

        $streak->forceFill(['current' => $read['current'], 'best' => max($streak->best, $read['best']), 'last_day' => $read['last_day']])->save();
    }

    /**
     * A member's streak from the streak days they have before this one — the history brought in, a streak running
     * before the row was made: the run ending on their latest, and the longest.
     *
     * @return array{current: int, best: int, last_day: string|null}
     */
    private static function fromHistory(int $userId, string $before): array
    {
        $days = EngagementFact::query()->where('user_id', $userId)->where('signal', EngagementSignal::StreakDay->value)
            ->where('local_day', '<', $before)->orderBy('local_day')->distinct()->pluck('local_day')->all();
        $current = 0;
        $best = 0;
        $previous = null;

        foreach ($days as $day) {
            $current = $previous !== null && self::daysBetween($previous, $day) === 1 ? $current + 1 : 1;
            $best = max($best, $current);
            $previous = $day;
        }

        return ['current' => $current, 'best' => $best, 'last_day' => $previous];
    }

    /**
     * The streak as it stands on a member's day: its days while the last counted day is today or yesterday, or the
     * days missed since are fewer than the freezes they hold — or none, broken.
     */
    public static function standing(?EngagementStreak $streak, string $today): int
    {
        if ($streak === null || $streak->last_day === null || $streak->current === 0) {
            return 0;
        }

        $missed = self::daysBetween($streak->last_day, $today) - 1;

        return $missed <= $streak->freezes ? $streak->current : 0;
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC'));
    }
}
