<?php

namespace App\Support\Traffic\Worth;

use App\Enums\TrafficValueBasis;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\TrafficVisit;
use App\Support\Traffic\Money\TrafficMoney;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * What a visit is worth. So far (`value_real`): the price of each goal it
 * brought, times its group's share — an account, its first post and its
 * return by the visit's own marks, any other by what was recorded of it
 * (TrafficVisitGoal). Still to come (`value_expected`), of the goals it
 * hasn't brought, each while it has time: before an account the best of the
 * steps it reached, less the part of each chance its age has used up, and
 * nothing once the visit is closed; after one, what an account leads on to.
 * A known visitor's visit may bring nothing more: it is worth the price of a
 * sign-in, times its group's share, when the visitor turned out to have an
 * account and signed in to it after arriving, and nothing when they were
 * known as they came. An account is priced as the visit's source prices it
 * in the visit's own set: its own account price when the set gives it one,
 * else the site's — always the site's for unpaid traffic.
 */
final class VisitValue
{
    public const int PAID_CLOSES_AFTER_WINDOW_DAYS = 7;

    public const int UNPAID_CLOSES_AFTER_DAYS = 14;

    public const int POST_BONUS_DAYS = 30;

    public const int RETURN_BONUS_DAYS = 7;

    /**
     * @param  list<PricedGoal>  $goals  those of the visit's own set
     * @param  WorthPrices  $prices  of the visit's own set, for its source
     * @param  array<int, string>  $brought  the price of each goal recorded of it, by goal
     * @param  array<string, array{value: BigDecimal, basis: TrafficValueBasis, chance: float}>  $reached  the steps before an account it reached, and what each is worth (GoalWorth::step())
     * @param  array<int, ChanceTable>  $tables  by goal
     * @return array{real: string, expected: string}
     */
    public static function of(TrafficVisit $visit, Slice $slice, array $goals, WorthPrices $prices, array $brought, bool $signedIn, array $reached, array $tables, ConfirmationCurve $curve, CarbonImmutable $now): array
    {
        $percent = (int) $visit->worth_percent;

        if ($visit->known) {
            return ['real' => TrafficMoney::stored($signedIn ? $prices->login($percent) : 0), 'expected' => TrafficMoney::stored(0)];
        }

        $real = self::earned($visit, $prices, $brought);
        $open = array_filter($goals, fn (PricedGoal $goal): bool => ! isset($brought[$goal->goal->id]) && self::isOpen($visit, $goal, $now));
        $toCome = function (string $step, float $spent) use ($open, $prices, $tables, $slice, $percent): BigDecimal {
            $sum = BigDecimal::zero();

            foreach ($open as $goal) {
                $chance = ($tables[$goal->goal->id] ?? new ChanceTable)->of($slice, $step)['chance'];
                $sum = $sum->plus(self::share($goal->priceAt($prices), self::remaining($chance, $spent), $percent));
            }

            return $sum;
        };

        if ($visit->account_at !== null) {
            return ['real' => TrafficMoney::stored($real), 'expected' => TrafficMoney::stored($toCome('account', 0.0))];
        }

        $expected = BigDecimal::zero();
        $closesAt = self::closesAt($visit->arrived_at, $visit->holds_until);

        if ($now->lessThan($closesAt)) {
            $spent = $curve->spent((int) $visit->arrived_at->diffInSeconds($now, true), (int) $visit->arrived_at->diffInSeconds($closesAt, true));

            foreach ($reached as $step => $worth) {
                // Set by hand, it is all the step is worth: what the visit brought already is a part of it.
                $value = $worth['basis'] === TrafficValueBasis::Manual
                    ? $worth['value']->minus($real)->multipliedBy(self::decimal(1 - $spent))
                    : $toCome($step, $spent);
                $expected = $value->isGreaterThan($expected) ? $value : $expected;
            }
        }

        return ['real' => TrafficMoney::stored($real), 'expected' => TrafficMoney::stored($expected)];
    }

    /**
     * What a visitor nobody knew brought so far: an account, its first post
     * and its return, and every goal recorded of the visit.
     *
     * @param  WorthPrices  $prices  of the visit's own set, for its source
     * @param  array<int, string>  $brought  the price of each goal recorded of it, by goal
     */
    public static function earned(TrafficVisit $visit, WorthPrices $prices, array $brought): BigDecimal
    {
        $percent = (int) $visit->worth_percent;
        $earned = $visit->account_at === null ? BigDecimal::zero() : $prices->earned($visit->post_published_at !== null, $visit->returned_at !== null, $percent);

        foreach ($brought as $price) {
            $earned = $earned->plus(self::share($price, 1.0, $percent));
        }

        return $earned;
    }

    /**
     * What a visit the tracker doesn't count — an unpaid visit to the rest of
     * the site — is worth: nothing so far, and nothing still to come.
     *
     * @return array{real: string, expected: string}
     */
    public static function nothing(): array
    {
        return ['real' => TrafficMoney::stored(0), 'expected' => TrafficMoney::stored(0)];
    }

    /** When a visit stops bringing anything new: 7 days after its paid window, 14 after an unpaid arrival. */
    public static function closesAt(CarbonImmutable $arrivedAt, ?CarbonImmutable $holdsUntil): CarbonImmutable
    {
        return $holdsUntil !== null ? $holdsUntil->addDays(self::PAID_CLOSES_AFTER_WINDOW_DAYS) : $arrivedAt->addDays(self::UNPAID_CLOSES_AFTER_DAYS);
    }

    /** The chance still to come: p(1 − F) / (1 − p·F). */
    public static function remaining(float $chance, float $spent): float
    {
        $denominator = 1 - $chance * $spent;

        return $denominator <= 0.0 ? 0.0 : $chance * (1 - $spent) / $denominator;
    }

    public static function decimal(float $value): BigDecimal
    {
        return BigDecimal::of(number_format(max(0.0, $value), 8, '.', ''));
    }

    /** Whether the visit can still bring a goal it hasn't: an account and what comes with one, before there is one, until the visit is closed; any other, while the goal has time. */
    private static function isOpen(TrafficVisit $visit, PricedGoal $goal, CarbonImmutable $now): bool
    {
        if (! $goal->isMarkedOnVisit()) {
            return $now->lessThan(($visit->holds_until ?? $visit->arrived_at)->addDays(max(1, self::days($goal))));
        }

        if ($visit->account_at === null) {
            return true;
        }

        $signedUp = $visit->signup_at ?? $visit->account_at;

        return match ($goal->goal->built_in?->price()) {
            'post_bonus' => $visit->post_published_at === null && $now->lessThan($signedUp->addDays(self::POST_BONUS_DAYS)),
            'returned_bonus' => $visit->returned_at === null && $now->lessThan($signedUp->addDays(self::RETURN_BONUS_DAYS)),
            default => false,
        };
    }

    private static function days(PricedGoal $goal): int
    {
        try {
            return GoalTime::days($goal->goal->counts());
        } catch (InvalidFunnelException) {
            return 0;
        }
    }

    private static function share(string $price, float $chance, int $percent): BigDecimal
    {
        return TrafficMoney::of($price)->multipliedBy(self::decimal($chance))->multipliedBy($percent)->dividedBy(100, TrafficMoney::SCALE, RoundingMode::HalfUp);
    }
}
