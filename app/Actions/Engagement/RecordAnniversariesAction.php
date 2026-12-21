<?php

namespace App\Actions\Engagement;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\SiteFacts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sign-up anniversaries (docs/architecture/engagement.md, "What the site
 * records"): a member whose own date today — in their own time zone — is the
 * date they signed up on, a year or more before, gets `account.anniversary`
 * for that year. One who signed up on 29 February keeps it on 28 February in
 * other years. Run once a day at noon UTC: every member's own date contains
 * that moment exactly once — a day is 24 hours wherever it is — so each gets
 * it on their own date. The accounts read are only those whose sign-up date is
 * near today's, by month and day on every engine.
 */
final class RecordAnniversariesAction
{
    private const int CHUNK = 500;

    public function __construct(private readonly SiteFacts $facts) {}

    /** @return int the anniversaries found */
    public function handle(CarbonImmutable $now): int
    {
        $found = 0;

        User::query()
            ->where('role', UserRole::User->value)
            ->whereNull('anonymized_at')
            ->where('created_at', '<=', $now->subDays(364))
            ->where(function (Builder $query) use ($now): void {
                foreach (self::signUpDays($now) as [$month, $day]) {
                    $query->orWhere(fn (Builder $date) => $date->whereMonth('created_at', $month)->whereDay('created_at', $day));
                }
            })
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($users) use ($now, &$found): void {
                foreach ($users as $user) {
                    $years = self::yearsToday($user, $now);

                    if ($years !== null) {
                        $this->facts->anniversary($user, $years, $now);
                        $found++;
                    }
                }
            });

        return $found;
    }

    /**
     * The days, in UTC, a member whose anniversary is today may have signed up on: a sifting of the members
     * before yearsToday() decides on each, which must leave none of them out.
     *
     * A member's own today is UTC's or a day either side, and their sign-up's own date was its UTC date or a
     * day either side, so the sign-up's UTC day is within two days of UTC's today. Within two days as the
     * sign-up's year counted them, which need not be this year's way: whether February had a 29th moves the
     * days around the end of it (1 March was the day after 28 February in 2023, two days after it in 2024).
     * So the days are taken in a common year and in a leap year both, and every one either gives is kept.
     *
     * @return list<array{int, int}> month and day
     */
    public static function signUpDays(CarbonImmutable $now): array
    {
        $days = [];

        // Any common year and any leap year: only whether February has its 29th matters.
        foreach ([2023, 2024] as $year) {
            $first = CarbonImmutable::create($year, $now->month, 1, 0, 0, 0, 'UTC');
            $today = $first->setDay(min($now->day, $first->daysInMonth));

            foreach (range(-2, 2) as $offset) {
                $day = $today->addDays($offset);
                $days[$day->format('m-d')] = [$day->month, $day->day];
            }
        }

        ksort($days);

        return array_values($days);
    }

    /** The years since the member signed up when today, on their own date, is the day; null on any other. */
    public static function yearsToday(User $user, CarbonImmutable $now): ?int
    {
        if ($user->created_at === null) {
            return null;
        }

        $zone = EngagementDay::zoneOf($user);
        $today = $now->setTimezone($zone);
        $signedUp = CarbonImmutable::instance($user->created_at)->setTimezone($zone);
        $years = $today->year - $signedUp->year;
        $leapDayKept = $signedUp->format('m-d') === '02-29' && ! $today->isLeapYear() && $today->format('m-d') === '02-28';

        return $years >= 1 && ($signedUp->format('m-d') === $today->format('m-d') || $leapDayKept) ? $years : null;
    }
}
