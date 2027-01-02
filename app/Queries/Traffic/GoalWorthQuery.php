<?php

namespace App\Queries\Traffic;

use App\Enums\TrafficValueBasis;
use App\Models\TrafficChanceRun;
use App\Models\TrafficPriceSet;
use App\Models\TrafficStepChance;
use App\Support\Traffic\Worth\GoalWorth;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\TrafficStep;
use App\Support\Traffic\Worth\WorthPrices;
use Brick\Math\BigDecimal;

/**
 * What each step of a slice is worth, goal by goal (Traffic sources → Value):
 * the chance of each goal with a price from the step, and what that makes at
 * the prices in force, from the last run that has the goals' chances.
 *
 * @phpstan-import-type Part from GoalWorth
 *
 * @phpstan-type Step array{value: BigDecimal, parts: list<Part>, byHand: BigDecimal|null}
 */
final class GoalWorthQuery
{
    public function __construct(private readonly TrafficWorthQuery $worth, private readonly PricedGoalsQuery $goals, private readonly SliceWorthQuery $slices) {}

    /**
     * @param  int  $rounds  how many a game of the slice has
     * @return array{run: TrafficChanceRun|null, latest: TrafficChanceRun|null, prices: WorthPrices, goals: list<PricedGoal>, percent: int, visitors: int, counted: array<int, int>, steps: array<string, Step>} latest, the newest run, whose goals may not be counted yet; prices, those of the slice; visitors, how many visits of it the run read; counted, of how many of them each goal there is a chance of was counted
     */
    public function steps(Slice $slice, int $rounds): array
    {
        $run = $this->slices->lastRun();
        $set = TrafficPriceSet::current();
        $goals = $this->goals->in($set);
        $percent = $this->worth->percent($run, $slice, $set);
        $latest = TrafficChanceRun::query()->where('status', 'finished')->orderByDesc('id')->first();

        if ($run === null) {
            return ['run' => null, 'latest' => $latest, 'prices' => $set->worth()->forSource($slice->sourceId), 'goals' => $goals, 'percent' => $percent, 'visitors' => 0, 'counted' => [], 'steps' => []];
        }

        $prices = $this->worth->pricesFor($set->worth(), $run, $slice);
        [$tables, $counted] = $this->slices->goalTables($run, $slice);
        $manual = $this->worth->manualValues($slice->gameId);
        $steps = [];

        // A sign-in is priced on its own, and leads to no goal.
        foreach (array_diff(TrafficStep::all($rounds), ['login']) as $step) {
            $byHand = isset($manual[$step]) ? GoalWorth::step($slice, $step, $goals, $prices, $percent, false, $manual[$step], $tables) : null;
            $steps[$step] = [
                ...GoalWorth::of($slice, $step, $goals, $prices, $percent, $tables),
                'byHand' => $byHand !== null && $byHand['basis'] === TrafficValueBasis::Manual ? $byHand['value'] : null,
            ];
        }

        return [
            'run' => $run,
            'latest' => $latest,
            'prices' => $prices->forSource($slice->sourceId),
            'goals' => $goals,
            'percent' => $percent,
            'visitors' => (int) TrafficStepChance::query()->where('run_id', $run->id)->where('slice_key', $slice->key())->where('step', 'opened')->value('visitors'),
            'counted' => $counted,
            'steps' => $steps,
        ];
    }
}
