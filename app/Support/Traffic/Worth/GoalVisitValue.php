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
 * What a visit is worth where its prices count by goals, as VisitValue says
 * it where they count by accounts. So far (`value_real`): the price of each
 * goal it brought, times its group's share — an account, its first post and
 * its return by the visit's own marks, any other by what was recorded of it
 * (TrafficVisitGoal). Still to come (`value_expected`), of the goals it
 * hasn't brought: before an account the best of the steps it reached, less
 * the part of each chance its age has used up, as an account's is; after one,
 * what an account leads on to, each goal while it has time; nothing once the
 * visit is closed. A known visitor's visit is worth a sign-in or nothing.
 */
final class GoalVisitValue
{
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

        $real = $visit->account_at === null ? BigDecimal::zero() : $prices->earned($visit->post_published_at !== null, $visit->returned_at !== null, $percent);

        foreach ($brought as $price) {
            $real = $real->plus(self::share($price, 1.0, $percent));
        }

        $open = array_filter($goals, fn (PricedGoal $goal): bool => ! isset($brought[$goal->goal->id]) && self::isOpen($visit, $goal, $now));
        $toCome = function (string $step, float $spent) use ($open, $prices, $tables, $slice, $percent): BigDecimal {
            $sum = BigDecimal::zero();

            foreach ($open as $goal) {
                $chance = ($tables[$goal->goal->id] ?? new ChanceTable)->of($slice, $step)['chance'];
                $sum = $sum->plus(self::share($goal->priceAt($prices), VisitValue::remaining($chance, $spent), $percent));
            }

            return $sum;
        };

        if ($visit->account_at !== null) {
            return ['real' => TrafficMoney::stored($real), 'expected' => TrafficMoney::stored($toCome('account', 0.0))];
        }

        $expected = BigDecimal::zero();
        $closesAt = VisitValue::closesAt($visit->arrived_at, $visit->holds_until);

        if ($now->lessThan($closesAt)) {
            $spent = $curve->spent((int) $visit->arrived_at->diffInSeconds($now, true), (int) $visit->arrived_at->diffInSeconds($closesAt, true));

            foreach ($reached as $step => $worth) {
                // Set by hand, it is all the step is worth: what the visit brought already is a part of it.
                $value = $worth['basis'] === TrafficValueBasis::Manual
                    ? $worth['value']->minus($real)->multipliedBy(VisitValue::decimal(1 - $spent))
                    : $toCome($step, $spent);
                $expected = $value->isGreaterThan($expected) ? $value : $expected;
            }
        }

        return ['real' => TrafficMoney::stored($real), 'expected' => TrafficMoney::stored($expected)];
    }

    /** Whether the visit can still bring a goal it hasn't: with an account, while the goal has time; before one, until the visit is closed. */
    private static function isOpen(TrafficVisit $visit, PricedGoal $goal, CarbonImmutable $now): bool
    {
        if ($visit->account_at === null) {
            return true;
        }

        $signedUp = $visit->signup_at ?? $visit->account_at;

        return match ($goal->goal->built_in?->price()) {
            'account_price' => false,
            'post_bonus' => $visit->post_published_at === null && $now->lessThan($signedUp->addDays(VisitValue::POST_BONUS_DAYS)),
            'returned_bonus' => $visit->returned_at === null && $now->lessThan($signedUp->addDays(VisitValue::RETURN_BONUS_DAYS)),
            default => $now->lessThan(($visit->holds_until ?? $visit->arrived_at)->addDays(max(1, self::days($goal)))),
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
        return TrafficMoney::of($price)->multipliedBy(VisitValue::decimal($chance))->multipliedBy($percent)->dividedBy(100, TrafficMoney::SCALE, RoundingMode::HalfUp);
    }
}
