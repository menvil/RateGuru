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
                // Today in UTC and the days either side: every zone's today is one of them.
                foreach ([$now->subDay(), $now, $now->addDay()] as $day) {
                    $query->orWhere(fn (Builder $date) => $date->whereMonth('created_at', $day->month)->whereDay('created_at', $day->day));

                    if ($day->month === 2 && $day->day === 28 && ! $day->isLeapYear()) {
                        $query->orWhere(fn (Builder $date) => $date->whereMonth('created_at', 2)->whereDay('created_at', 29));
                    }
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
