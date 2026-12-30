<?php

namespace App\Support\Traffic\Worth;

use App\Enums\TrafficStepValueMode;
use App\Enums\TrafficValueBasis;
use App\Support\Traffic\Money\TrafficMoney;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What reaching a step is worth by the goals that have a price: for each, the
 * chance that a new visitor who reached the step reaches it times its price,
 * added up, times the country group's share. A confirmed account is that goal
 * reached, whatever its chance was. In force where a set of prices counts by
 * goals, and shown beside the worth by accounts (StepWorth) where it doesn't.
 *
 * @phpstan-type Part array{goal: PricedGoal, chance: float, price: string, value: BigDecimal, thin: bool}
 */
final class GoalWorth
{
    /**
     * A step as it counts for a visit, beside what StepWorth says of it: a
     * sign-in at its own price and nothing else of a known visitor; the value
     * set by hand when it always counts, or while the slice has too few
     * accounts to stand on; else what the goals make it. Its chance is that
     * of an account.
     *
     * @param  list<PricedGoal>  $goals
     * @param  array{value: string, mode: TrafficStepValueMode}|null  $manual
     * @param  array<int, ChanceTable>  $tables  by goal
     * @param  list<int>  $brought  goals certain by now: a visit brought them already
     * @return array{value: BigDecimal, basis: TrafficValueBasis, chance: float}
     */
    public static function step(Slice $slice, string $step, array $goals, WorthPrices $prices, int $percent, bool $known, ?array $manual, array $tables, array $brought = []): array
    {
        if ($step === 'login') {
            return ['value' => $prices->login($percent), 'basis' => TrafficValueBasis::Outcome, 'chance' => 0.0];
        }

        if ($known) {
            return ['value' => BigDecimal::zero(), 'basis' => TrafficValueBasis::None, 'chance' => 0.0];
        }

        $worth = self::of($slice, $step, $goals, $prices, $percent, $tables, $brought)['value'];

        if ($step === 'account') {
            return ['value' => $worth, 'basis' => TrafficValueBasis::Outcome, 'chance' => 1.0];
        }

        $account = self::accounts($goals, $tables)->of($slice, $step);

        if ($manual !== null && ($manual['mode'] === TrafficStepValueMode::Always || $account['thin'])) {
            return ['value' => TrafficMoney::of($manual['value']), 'basis' => TrafficValueBasis::Manual, 'chance' => $account['chance']];
        }

        return ['value' => $worth, 'basis' => $account['thin'] ? TrafficValueBasis::Leaning : TrafficValueBasis::Measured, 'chance' => $account['chance']];
    }

    /**
     * The chances of a confirmed account among those of the goals.
     *
     * @param  list<PricedGoal>  $goals
     * @param  array<int, ChanceTable>  $tables  by goal
     */
    public static function accounts(array $goals, array $tables): ChanceTable
    {
        $account = array_find($goals, fn (PricedGoal $goal): bool => $goal->goal->built_in?->price() === 'account_price');

        return $account === null ? new ChanceTable : $tables[$account->goal->id] ?? new ChanceTable;
    }

    /**
     * @param  list<PricedGoal>  $goals
     * @param  WorthPrices  $prices  those of the slice
     * @param  array<int, ChanceTable>  $tables  by goal
     * @param  list<int>  $brought  goals certain by now
     * @return array{value: BigDecimal, parts: list<Part>}
     */
    public static function of(Slice $slice, string $step, array $goals, WorthPrices $prices, int $percent, array $tables, array $brought = []): array
    {
        $prices = $prices->forSource($slice->sourceId);
        $sum = BigDecimal::zero();
        $parts = [];

        foreach ($goals as $goal) {
            $row = ($tables[$goal->goal->id] ?? new ChanceTable)->of($slice, $step);
            $chance = in_array($goal->goal->id, $brought, true) || ($step === 'account' && $goal->goal->built_in?->price() === 'account_price') ? 1.0 : $row['chance'];
            $price = $goal->priceAt($prices);
            $value = TrafficMoney::of($price)
                ->multipliedBy(BigDecimal::of(number_format($chance, 8, '.', '')))
                ->multipliedBy($percent)
                ->dividedBy(100, TrafficMoney::SCALE, RoundingMode::HalfUp);
            $sum = $sum->plus($value);
            $parts[] = ['goal' => $goal, 'chance' => $chance, 'price' => $price, 'value' => $value, 'thin' => $row['thin']];
        }

        return ['value' => $sum, 'parts' => $parts];
    }
}
