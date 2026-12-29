<?php

namespace App\Queries\Traffic;

use App\Enums\TrafficValueBasis;
use App\Models\TrafficChanceRun;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Models\TrafficStepChance;
use App\Support\Traffic\Money\TrafficMoney;
use App\Support\Traffic\Worth\ChanceTable;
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
 * → Value): as it is in force — the chance of an account times what an
 * account brings (StepWorth) — and by the goals with a price, each by its own
 * chance (GoalWorth). Both from the last run that has the goals' chances, at
 * the prices in force; each goal from those of the visits today's is of that
 * had its whole time.
 *
 * @phpstan-type Part array{goal: PricedGoal, chance: float, price: string, value: BigDecimal, thin: bool, today: array{chance: float, value: BigDecimal}|null}
 * @phpstan-type Step array{today: BigDecimal, byGoals: BigDecimal, parts: list<Part>, byHand: BigDecimal|null}
 */
final class GoalWorthQuery
{
    public function __construct(private readonly TrafficWorthQuery $worth, private readonly PricedGoalsQuery $goals) {}

    /** The last run whose goals were counted; null before any was. */
    public function lastRun(): ?TrafficChanceRun
    {
        return TrafficChanceRun::query()->where('status', 'finished')->whereNotNull('goals_counted_at')->orderByDesc('id')->first();
    }

    /**
     * @param  int  $rounds  how many a game of the slice has
     * @return array{run: TrafficChanceRun|null, latest: TrafficChanceRun|null, prices: WorthPrices, goals: list<PricedGoal>, percent: int, visitors: int, counted: array<int, int>, steps: array<string, Step>} latest being the newest run, whose goals may not be counted yet; prices, those of the slice; visitors, how many visits of it today's is of; counted, how many each goal there is a chance of is
     */
    public function compare(Slice $slice, int $rounds): array
    {
        $run = $this->lastRun();
        $set = TrafficPriceSet::current();
        $goals = $this->goals->in($set);
        $percent = $this->worth->percent($run, $slice, $set);
        $latest = TrafficChanceRun::query()->where('status', 'finished')->orderByDesc('id')->first();

        if ($run === null) {
            return ['run' => null, 'latest' => $latest, 'prices' => $set->worth()->forSource($slice->sourceId), 'goals' => $goals, 'percent' => $percent, 'visitors' => 0, 'counted' => [], 'steps' => []];
        }

        $prices = $this->worth->pricesFor($set->worth(), $run, $slice);
        $table = $this->worth->table($run, $slice);
        [$tables, $counted] = $this->tables($run, $slice);
        $manual = $this->worth->manualValues($slice->gameId);
        $rates = ['account_price' => 1.0, 'post_bonus' => $table->of($slice, 'post_bonus')['chance'], 'returned_bonus' => $table->of($slice, 'returned_bonus')['chance']];
        $steps = [];

        // A sign-in is priced on its own, and leads to no goal.
        foreach (array_diff(TrafficStep::all($rounds), ['login']) as $step) {
            $today = StepWorth::of($slice, $step, $prices, $percent, false, null, $table);
            $inForce = isset($manual[$step]) ? StepWorth::of($slice, $step, $prices, $percent, false, $manual[$step], $table) : $today;
            $byGoals = GoalWorth::of($slice, $step, $goals, $prices, $percent, $tables);
            $steps[$step] = [
                'today' => $today['value'],
                'byGoals' => $byGoals['value'],
                'parts' => array_map(function (array $part) use ($today, $rates, $percent): array {
                    $rate = $rates[$part['goal']->goal->built_in?->price() ?? ''] ?? null;

                    return [...$part, 'today' => $rate === null ? null : [
                        'chance' => $today['chance'] * $rate,
                        'value' => TrafficMoney::of($part['price'])->multipliedBy(BigDecimal::of(number_format($today['chance'] * $rate, 8, '.', '')))->multipliedBy($percent)->dividedBy(100, TrafficMoney::SCALE, RoundingMode::HalfUp),
                    ]];
                }, $byGoals['parts']),
                'byHand' => $inForce['basis'] === TrafficValueBasis::Manual ? $inForce['value'] : null,
            ];
        }

        return ['run' => $run, 'latest' => $latest, 'prices' => $prices->forSource($slice->sourceId), 'goals' => $goals, 'percent' => $percent, 'visitors' => (int) TrafficStepChance::query()->where('run_id', $run->id)->where('slice_key', $slice->key())->where('step', 'opened')->value('visitors'), 'counted' => $counted, 'steps' => $steps];
    }

    /** @return array{0: array<int, ChanceTable>, 1: array<int, int>} each goal's chances in the slice and every one above it, and how many visits the slice's own are of */
    private function tables(TrafficChanceRun $run, Slice $slice): array
    {
        $rows = $visits = [];
        $keys = array_map(fn (Slice $candidate): string => $candidate->key(), $slice->chain());

        foreach (TrafficGoalChance::query()->where('run_id', $run->id)->whereIn('slice_key', $keys)->get(['goal_id', 'slice_key', 'step', 'visitors', 'chance', 'thin']) as $row) {
            $rows[$row->goal_id][$row->slice_key][$row->step] = ['chance' => (string) $row->chance, 'thin' => $row->thin];
            $visits[$row->goal_id] = $row->step === 'opened' && $row->slice_key === $slice->key() ? $row->visitors : $visits[$row->goal_id] ?? 0;
        }

        return [array_map(fn (array $chances): ChanceTable => new ChanceTable($chances), $rows), $visits];
    }
}
