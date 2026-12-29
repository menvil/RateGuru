<?php

namespace App\Support\Traffic\Worth;

use App\Support\Traffic\Money\TrafficMoney;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What reaching a step is worth by the goals that have a price: for each, the
 * chance that a new visitor who reached the step reaches it times its price,
 * added up, times the country group's share. A confirmed account is that goal
 * reached, whatever its chance was. Shown beside the worth in force
 * (StepWorth), which nothing here changes.
 *
 * @phpstan-type Part array{goal: PricedGoal, chance: float, price: string, value: BigDecimal, thin: bool}
 */
final class GoalWorth
{
    /**
     * @param  list<PricedGoal>  $goals
     * @param  WorthPrices  $prices  those of the slice
     * @param  array<int, ChanceTable>  $tables  by goal
     * @return array{value: BigDecimal, parts: list<Part>}
     */
    public static function of(Slice $slice, string $step, array $goals, WorthPrices $prices, int $percent, array $tables): array
    {
        $prices = $prices->forSource($slice->sourceId);
        $sum = BigDecimal::zero();
        $parts = [];

        foreach ($goals as $goal) {
            $row = ($tables[$goal->goal->id] ?? new ChanceTable)->of($slice, $step);
            $chance = $step === 'account' && $goal->goal->built_in?->price() === 'account_price' ? 1.0 : $row['chance'];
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
