<?php

namespace App\Support\Traffic\Worth;

use App\Enums\TrafficStepValueMode;
use App\Enums\TrafficValueBasis;
use App\Models\TrafficChanceRun;
use Brick\Math\BigDecimal;

/**
 * What the steps of a slice are worth at a set of prices, by the goals the
 * set gives a price (GoalWorth). Everything that shows or tells a worth asks
 * this (SliceWorthQuery).
 *
 * @phpstan-import-type Part from GoalWorth
 */
final readonly class SliceWorth
{
    /**
     * @param  TrafficChanceRun|null  $run  the run the chances are of; null before any goal was counted
     * @param  list<PricedGoal>  $goals  those with a price in the set
     * @param  array<int, ChanceTable>  $tables  the chances of each goal
     */
    public function __construct(
        public Slice $slice,
        public ?TrafficChanceRun $run,
        public array $goals,
        public array $tables = [],
    ) {}

    /**
     * @param  array{value: string, mode: TrafficStepValueMode}|null  $manual
     * @param  list<int>  $brought  goals the visit asked of brought already
     * @return array{value: BigDecimal, basis: TrafficValueBasis, chance: float}
     */
    public function step(string $step, WorthPrices $prices, int $percent, bool $known = false, ?array $manual = null, array $brought = []): array
    {
        return GoalWorth::step($this->slice, $step, $this->goals, $prices, $percent, $known, $manual, $this->tables, $brought);
    }

    /** What an account brings here on average. */
    public function account(WorthPrices $prices, int $percent): BigDecimal
    {
        return $this->step('account', $prices, $percent)['value'];
    }

    /** @return list<Part> what each goal adds to that */
    public function accountParts(WorthPrices $prices, int $percent): array
    {
        return GoalWorth::of($this->slice, 'account', $this->goals, $prices, $percent, $this->tables)['parts'];
    }

    /** Whether the chances of a step lean on the slice above: an account's. */
    public function isThin(string $step): bool
    {
        return $this->accounts()->of($this->slice, $step)['thin'];
    }

    public function isEmpty(): bool
    {
        return $this->accounts()->isEmpty();
    }

    private function accounts(): ChanceTable
    {
        return GoalWorth::accounts($this->goals, $this->tables);
    }
}
