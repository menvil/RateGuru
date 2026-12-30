<?php

namespace App\Queries\Traffic;

use App\Enums\TrafficValueBasis;
use App\Models\TrafficChanceRun;
use App\Models\TrafficPriceSet;
use App\Models\TrafficStepChance;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Worth\GoalWorth;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\StepWorth;
use App\Support\Traffic\Worth\TrafficStep;
use App\Support\Traffic\Worth\WorthPrices;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The worth of each step worked out both ways, side by side (Traffic sources
 * → Value): by accounts — the chance of one times what it brings (StepWorth)
 * — and by the goals with a price, each by its own chance (GoalWorth),
 * whichever is in force. Both from the last run that has the goals' chances, at
 * the prices in force; each goal from those of the visits the other is of that
 * had its whole time.
 *
 * @phpstan-type Part array{goal: PricedGoal, chance: float, price: string, value: BigDecimal, thin: bool, byAccounts: array{chance: float, value: BigDecimal}|null}
 * @phpstan-type Step array{byAccounts: BigDecimal, byGoals: BigDecimal, parts: list<Part>, byHand: BigDecimal|null}
 */
final class GoalWorthQuery
{
    public function __construct(private readonly TrafficWorthQuery $worth, private readonly PricedGoalsQuery $goals, private readonly SliceWorthQuery $slices) {}

    /**
     * @param  int  $rounds  how many a game of the slice has
     * @return array{inForce: bool, run: TrafficChanceRun|null, latest: TrafficChanceRun|null, prices: WorthPrices, goals: list<PricedGoal>, percent: int, visitors: int, counted: array<int, int>, steps: array<string, Step>} inForce being whether the worth by goals is the one in force; latest, the newest run, whose goals may not be counted yet; prices, those of the slice; visitors, how many visits of it the worth by accounts is of; counted, how many each goal there is a chance of is
     */
    public function compare(Slice $slice, int $rounds): array
    {
        $run = $this->slices->lastGoalRun();
        $set = TrafficPriceSet::current();
        $goals = $this->goals->in($set);
        $percent = $this->worth->percent($run, $slice, $set);
        $latest = TrafficChanceRun::query()->where('status', 'finished')->orderByDesc('id')->first();

        if ($run === null) {
            return ['inForce' => false, 'run' => null, 'latest' => $latest, 'prices' => $set->worth()->forSource($slice->sourceId), 'goals' => $goals, 'percent' => $percent, 'visitors' => 0, 'counted' => [], 'steps' => []];
        }

        $prices = $this->worth->pricesFor($set->worth(), $run, $slice);
        $table = $this->worth->table($run, $slice);
        [$tables, $counted] = $this->slices->goalTables($run, $slice);
        $manual = $this->worth->manualValues($slice->gameId);
        $rates = ['account_price' => 1.0, 'post_bonus' => $table->of($slice, 'post_bonus')['chance'], 'returned_bonus' => $table->of($slice, 'returned_bonus')['chance']];
        $steps = [];

        // A sign-in is priced on its own, and leads to no goal.
        foreach (array_diff(TrafficStep::all($rounds), ['login']) as $step) {
            $byAccounts = StepWorth::of($slice, $step, $prices, $percent, false, null, $table);
            $byHand = ! isset($manual[$step]) ? null : ($set->countsByGoals()
                ? GoalWorth::step($slice, $step, $goals, $prices, $percent, false, $manual[$step], $tables)
                : StepWorth::of($slice, $step, $prices, $percent, false, $manual[$step], $table));
            $byGoals = GoalWorth::of($slice, $step, $goals, $prices, $percent, $tables);
            $steps[$step] = [
                'byAccounts' => $byAccounts['value'],
                'byGoals' => $byGoals['value'],
                'parts' => array_map(function (array $part) use ($byAccounts, $rates, $percent): array {
                    $rate = $rates[$part['goal']->goal->built_in?->price() ?? ''] ?? null;

                    return [...$part, 'byAccounts' => $rate === null ? null : [
                        'chance' => $byAccounts['chance'] * $rate,
                        'value' => TrafficMoney::of($part['price'])->multipliedBy(BigDecimal::of(number_format($byAccounts['chance'] * $rate, 8, '.', '')))->multipliedBy($percent)->dividedBy(100, TrafficMoney::SCALE, RoundingMode::HalfUp),
                    ]];
                }, $byGoals['parts']),
                'byHand' => $byHand !== null && $byHand['basis'] === TrafficValueBasis::Manual ? $byHand['value'] : null,
            ];
        }

        return ['inForce' => $set->countsByGoals(), 'run' => $run, 'latest' => $latest, 'prices' => $prices->forSource($slice->sourceId), 'goals' => $goals, 'percent' => $percent, 'visitors' => (int) TrafficStepChance::query()->where('run_id', $run->id)->where('slice_key', $slice->key())->where('step', 'opened')->value('visitors'), 'counted' => $counted, 'steps' => $steps];
    }
}
