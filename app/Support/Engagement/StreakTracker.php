<?php

namespace App\Support\Engagement;

use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Jobs\Engagement\EvaluateEngagementJob;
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

        if (is_string($known) && ($localDay === $known || ($localDay < $known && self::acted($userId, $localDay)))) {
            return;
        }

        if ($known === null) {
            self::ensure($userId);
        }

        $streak = EngagementStreak::query()->lockForUpdate()->findOrFail($userId);

        // A day before the last — an action looked at after one of a later day, or a guest's day claimed — takes its
        // place in the run rather than being passed over.
        if ($streak->last_day !== null && $localDay <= $streak->last_day) {
            $this->countEarlier($streak, $localDay, $at);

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

        self::giveWeeks($streak, intdiv($streak->current, 7) - intdiv($was, 7), $settings);
        $streak->best = max($streak->best, $streak->current);
        $streak->last_day = $localDay;
        $streak->save();

        $this->facts->writeForMember($userId, EngagementSignal::StreakDay, EngagementSubject::day($localDay), $at, $localDay, 1);
    }

    /**
     * Days of a member's counted at once — a guest's, claimed — each as one acted on is, the earliest first: those after
     * the last counted kept over the days between by the freezes held, as the member's own actions are.
     *
     * @param  array<int, string>  $days
     */
    public function countDays(int $userId, array $days, CarbonImmutable $at): void
    {
        $days = array_values(array_unique($days));
        sort($days);

        foreach ($days as $day) {
            $this->countDay($userId, $day, $at);
        }
    }

    /**
     * A day before the member's last counted, counted only now: a day a freeze kept is one they acted on after all —
     * the freeze given back, the frozen day gone — and a day the streak has none of joins the runs either side of it,
     * a freeze given for each week the joined run reaches that neither did alone. The streak held.
     */
    private function countEarlier(EngagementStreak $streak, string $day, CarbonImmutable $at): void
    {
        $userId = (int) $streak->user_id;
        $owner = EngagementFact::ownerOfUser($userId);
        $subject = EngagementSubject::day($day)->key;
        $kept = EngagementFact::query()->where('owner', $owner)->where('signal', EngagementSignal::StreakDay->value)->where('subject', $subject)->value('value');

        if ($kept !== null && (int) $kept === 1) {
            return;
        }

        if ($kept !== null) {
            self::thaw($streak, $day);

            return;
        }

        $days = array_flip(self::streakDays($userId, '9999-12-31'));
        $before = self::runFrom($days, $day, -1);
        $after = self::runFrom($days, $day, 1);
        $this->facts->writeForMember($userId, EngagementSignal::StreakDay, EngagementSubject::day($day), $at, $day, 1);

        $joined = $before + 1 + $after;

        // Joining the run that ends on the last counted day, it is the streak going on now.
        if ($streak->last_day !== null && CarbonImmutable::parse($day, 'UTC')->addDays($after)->format('Y-m-d') === $streak->last_day) {
            $streak->current = $joined;
        }

        self::giveWeeks($streak, intdiv($joined, 7) - intdiv($before, 7) - intdiv($after, 7), StreakSettings::current());
        $streak->best = max($streak->best, $joined);
        $streak->save();
    }

    /**
     * A day a freeze kept that the member did act on after all — an action of it counted late, or brought in by the
     * history: a day they acted on, the freeze it took given back and its frozen day gone. The streak held.
     */
    public static function thaw(EngagementStreak $streak, string $day): void
    {
        $userId = (int) $streak->user_id;
        $owner = EngagementFact::ownerOfUser($userId);
        $subject = EngagementSubject::day($day)->key;
        $thawed = EngagementFact::query()->where('owner', $owner)->where('signal', EngagementSignal::StreakDay->value)->where('subject', $subject)
            ->where('value', 0)->update(['value' => 1]);

        if ($thawed === 0) {
            return;
        }

        // Its XP, where a frozen day has any, goes with it: the member's level is read again once this commits.
        EngagementFact::query()->where('owner', $owner)->where('signal', EngagementSignal::DayFrozen->value)->where('subject', $subject)->delete();
        EvaluateEngagementJob::dispatch($userId)->afterCommit();
        $streak->freezes++;
        $streak->save();
    }

    /**
     * How many streak days run on in a row from a day's neighbour, one way: -1 back, 1 forward.
     *
     * @param  array<string, int>  $days  the streak days ("Y-m-d"), as keys
     */
    private static function runFrom(array $days, string $day, int $way): int
    {
        $run = 0;
        $next = CarbonImmutable::parse($day, 'UTC')->addDays($way);

        while (isset($days[$next->format('Y-m-d')])) {
            $run++;
            $next = $next->addDays($way);
        }

        return $run;
    }

    /**
     * Freezes for weeks a run reached in a row, while the member holds fewer than the most: as many as it reached,
     * never more than there is room for, and never any taken away where they hold more than the most now is.
     */
    private static function giveWeeks(EngagementStreak $streak, int $weeks, StreakSettings $settings): void
    {
        $room = $settings->mostFreezes - $streak->freezes;

        if ($settings->freezeEveryWeekKept && $weeks > 0 && $room > 0) {
            $streak->freezes += min($weeks, $room);
        }
    }

    /** Whether a member acted on a day of their streak: a streak day of theirs that no freeze kept. */
    private static function acted(int $userId, string $day): bool
    {
        return (int) EngagementFact::query()->where('owner', EngagementFact::ownerOfUser($userId))->where('signal', EngagementSignal::StreakDay->value)
            ->where('subject', EngagementSubject::day($day)->key)->value('value') === 1;
    }

    /**
     * A member's streak read again from all their streak days — a history brought in after the row was made: the run
     * ending on their latest, its best kept where it was higher. The history gives no freezes, as a row made from it
     * gives none. A member with no row yet gets one from these days on their next counted action. The streak held.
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

    /** @return list<string> a member's streak days before a day, the earliest first */
    private static function streakDays(int $userId, string $before): array
    {
        return array_values(EngagementFact::query()->where('user_id', $userId)->where('signal', EngagementSignal::StreakDay->value)
            ->where('local_day', '<', $before)->orderBy('local_day')->distinct()->pluck('local_day')->map(fn (mixed $day): string => (string) $day)->all());
    }

    /**
     * Streak freezes a member is given — a quest's reward — up to the most a member holds, never taking any away.
     * Called inside the caller's transaction.
     */
    public function giveFreezes(int $userId, int $count, string $localDay): void
    {
        if ($count < 1) {
            return;
        }

        self::ensure($userId);
        $streak = EngagementStreak::query()->lockForUpdate()->findOrFail($userId);
        $most = StreakSettings::current()->mostFreezes;

        if ($streak->freezes < $most) {
            $streak->freezes = min($most, $streak->freezes + $count);
            $streak->save();
        }
    }

    /**
     * The member's streak row, made if there is none — from all their streak days so far, the history's included, those
     * after the day being counted too: a day older than the history's last, a guest's claimed, then takes its place in
     * that run — so two first actions at once wait for each other on it rather than both making it. An upsert: a second
     * one meets the row with its own lock, never two shared locks each waiting to be the one that writes.
     */
    private static function ensure(int $userId): void
    {
        if (EngagementStreak::query()->whereKey($userId)->doesntExist()) {
            EngagementStreak::query()->upsert([['user_id' => $userId, ...self::fromHistory($userId, '9999-12-31'), 'created_at' => now(), 'updated_at' => now()]], ['user_id'], ['user_id']);
        }
    }

    /**
     * A member's streak from the streak days they have before this one — the history brought in, a streak running
     * before the row was made: the run ending on their latest, and the longest.
     *
     * @return array{current: int, best: int, last_day: string|null}
     */
    private static function fromHistory(int $userId, string $before): array
    {
        $days = self::streakDays($userId, $before);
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

    /**
     * The freezes a member holds that are theirs to use, on a day of theirs: those the days missed since their last
     * counted one will take as they come back are spoken for. A streak broken spends none.
     */
    public static function freezesLeft(?EngagementStreak $streak, string $today): int
    {
        if ($streak === null) {
            return 0;
        }

        $missed = $streak->last_day === null ? 0 : max(0, self::daysBetween($streak->last_day, $today) - 1);

        return self::standing($streak, $today) > 0 ? $streak->freezes - $missed : $streak->freezes;
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC'));
    }
}
