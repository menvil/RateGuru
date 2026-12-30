<?php

namespace App\Support\Traffic\Worth;

use App\Enums\TrafficStepValueMode;
use App\Enums\TrafficValueBasis;
use App\Models\TrafficChanceRun;
use Brick\Math\BigDecimal;

/**
 * What the steps of a slice are worth as a set of prices counts it: by the
 * chance of an account (StepWorth), or by the goals with a price (GoalWorth).
 * Everything that shows or tells a worth in force asks this, so all of it
 * changes over at once (SliceWorthQuery).
 *
 * @phpstan-import-type Part from GoalWorth
 */
final readonly class SliceWorth
{
    /**
     * @param  TrafficChanceRun|null  $run  the run the chances are of
     * @param  ChanceTable  $table  the chances of an account
     * @param  list<PricedGoal>|null  $goals  the goals the set counts by; null of one that counts by accounts
     * @param  array<int, ChanceTable>  $tables  the chances of each goal
     */
    public function __construct(
        public Slice $slice,
        public ?TrafficChanceRun $run,
        public ChanceTable $table,
        public ?array $goals = null,
        public array $tables = [],
    ) {}

    /**
     * @param  array{value: string, mode: TrafficStepValueMode}|null  $manual
     * @param  list<int>  $brought  goals the visit asked of brought already
     * @return array{value: BigDecimal, basis: TrafficValueBasis, chance: float}
     */
    public function step(string $step, WorthPrices $prices, int $percent, bool $known = false, ?array $manual = null, array $brought = []): array
    {
        return $this->goals === null
            ? StepWorth::of($this->slice, $step, $prices, $percent, $known, $manual, $this->table)
            : GoalWorth::step($this->slice, $step, $this->goals, $prices, $percent, $known, $manual, $this->tables, $brought);
    }

    /** What an account brings here on average. */
    public function account(WorthPrices $prices, int $percent): BigDecimal
    {
        return $this->step('account', $prices, $percent)['value'];
    }

    /** @return list<Part>|null what each goal adds to that; null where the worth counts by accounts */
    public function accountParts(WorthPrices $prices, int $percent): ?array
    {
        return $this->goals === null ? null : GoalWorth::of($this->slice, 'account', $this->goals, $prices, $percent, $this->tables)['parts'];
    }

    /** Whether the chances of a step lean on the slice above: an account's, whichever way the worth counts. */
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
        return $this->goals === null ? $this->table : GoalWorth::accounts($this->goals, $this->tables);
    }
}
