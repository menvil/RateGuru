<?php

namespace App\Actions\Traffic;

use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\Funnel;
use App\Models\TrafficChanceRun;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Traffic\PricedGoalsQuery;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Support\Traffic\Worth\ChanceCalculator;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Works out the chance of each goal with a price from every step, for the
 * slices the chances of an account are worked out for, and keeps them with
 * the run those are of: what the worth by goals is made of (GoalWorth). Of
 * each the prices in force name, and of any other that visits which came
 * under older ones still count by.
 *
 * Of the visits the run's own chances are of, however much later a goal is
 * counted. A goal is counted at a time, each reading months of moments, and
 * written at once with the version of it that was counted — so a goal reads as
 * counted only once it is, and one changed meanwhile is counted again. One
 * that fails leaves the others theirs and is tried twice more, then left
 * until the next night or until it changes; until it is counted the run has
 * its chances of the run before, so nothing is worth less for a night that
 * went wrong. A new run is read by nobody before each of its goals was asked
 * for once (SliceWorthQuery::lastGoalRun()).
 */
final class WorkOutGoalChancesAction
{
    /** How many of the last runs keep theirs: nothing reads those of any but the last. */
    private const int RUNS_KEPT = 3;

    /** How many times a goal that fails is counted for one run. */
    public const int TRIES = 3;

    public function __construct(private readonly PricedGoalsQuery $goals, private readonly TrafficGoalSampleQuery $sample, private readonly AnalyticsRollupGate $gate) {}

    /** Whether the run lacks the chances of a goal with a price as it is now, or has those of one without a price any more. */
    public function isBehind(TrafficChanceRun $run): bool
    {
        $priced = $this->goals->inUse(CarbonImmutable::now());

        return $this->missing($run, $priced) !== [] || self::unpriced($run, $priced) !== [];
    }

    /** How many goals were counted; null when the moments can't be read now, and nothing changed. */
    public function handle(TrafficChanceRun $run): ?int
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $priced = $this->goals->inUse(CarbonImmutable::now());
        $groups = TrafficPriceSet::query()->findOrFail($run->price_set_id)->country_groups;
        $this->forget($run, self::unpriced($run, $priced));
        $counted = 0;

        foreach ($this->missing($run, $priced) as $goal) {
            try {
                $this->write($run, $goal->goal, ChanceCalculator::calculate($this->cells($goal, $run->matured_before), $groups, TrafficGoalSampleQuery::MILESTONES));
                $counted++;
            } catch (Throwable $failed) {
                report($failed);
                $this->fail($run, $goal->goal);
            }
        }

        // Of a run none of whose goals could be counted nothing is to be read: the one before it still says more.
        if ($counted > 0 || ($run->goals_counted_at === null && $priced === [])) {
            $run->forceFill(['goals_counted_at' => now()])->save();
            $this->keepLatest();
        }

        return $counted;
    }

    /**
     * @param  list<PricedGoal>  $priced
     * @return list<PricedGoal> those the run has no chances of as they are now, but for one tried often enough
     */
    private function missing(TrafficChanceRun $run, array $priced): array
    {
        return array_values(array_filter($priced, fn (PricedGoal $goal): bool => ! $run->hasCounted($goal->goal) && $run->timesFailed($goal->goal) < self::TRIES));
    }

    /**
     * @param  list<PricedGoal>  $priced
     * @return list<int> the goals the run has chances of that have no price now
     */
    private static function unpriced(TrafficChanceRun $run, array $priced): array
    {
        return array_values(array_diff(array_map(intval(...), array_keys($run->goals ?? [])), array_map(fn (PricedGoal $goal): int => $goal->goal->id, $priced)));
    }

    /** @param  list<array{slice: Slice, step: string, visitors: int, accounts: int, chance: float, thin: bool, ...}>  $chances */
    private function write(TrafficChanceRun $run, Funnel $goal, array $chances): void
    {
        DB::transaction(function () use ($run, $goal, $chances): void {
            TrafficGoalChance::query()->where('run_id', $run->id)->where('goal_id', $goal->id)->delete();

            foreach (array_chunk($chances, 500) as $chunk) {
                TrafficGoalChance::query()->insert(array_map(fn (array $row): array => [
                    'run_id' => $run->id,
                    'goal_id' => $goal->id,
                    'slice_key' => $row['slice']->key(),
                    'step' => $row['step'],
                    'visitors' => $row['visitors'],
                    'reached' => $row['accounts'],
                    'chance' => number_format($row['chance'], 8, '.', ''),
                    'thin' => $row['thin'],
                ], $chunk));
            }

            $run->forceFill(['goals' => [$goal->id => $goal->lock_version] + ($run->goals ?? []), 'goals_failed' => array_diff_key($run->goals_failed ?? [], [$goal->id => true]) ?: null])->save();
        });
    }

    private function fail(TrafficChanceRun $run, Funnel $goal): void
    {
        DB::transaction(function () use ($run, $goal): void {
            $has = isset($run->goals[$goal->id]) ? [] : $this->carry($run, $goal);
            $run->forceFill([
                'goals' => $has + ($run->goals ?? []) ?: null,
                'goals_failed' => [$goal->id => [$goal->lock_version, $run->timesFailed($goal) + 1]] + ($run->goals_failed ?? []),
            ])->save();
        });
    }

    /**
     * Gives the run the chances of the goal the last run that has any of it
     * has — of the country groups only while they are the same: a group can
     * have the same key and other countries since, and a slice without a
     * chance leans on the one above.
     *
     * @return array<int, int> the goal with the version those are of; nothing where there are none
     */
    private function carry(TrafficChanceRun $run, Funnel $goal): array
    {
        $before = TrafficChanceRun::query()->whereNotNull('goals_counted_at')->where('id', '<', $run->id)->orderByDesc('id')->limit(self::RUNS_KEPT)->get()
            ->first(fn (TrafficChanceRun $before): bool => isset($before->goals[$goal->id]));

        if ($before === null) {
            return [];
        }

        $groups = TrafficPriceSet::query()->whereKey([$before->price_set_id, $run->price_set_id])->get()->pluck('country_groups');
        $chances = TrafficGoalChance::query()->where('run_id', $before->id)->where('goal_id', $goal->id)->toBase()->get(['goal_id', 'slice_key', 'step', 'visitors', 'reached', 'chance', 'thin'])
            ->when($groups->first() !== $groups->last(), fn (Collection $rows): Collection => $rows->reject(fn (object $row): bool => preg_match('/(^|\|)k:/', $row->slice_key) === 1));

        foreach ($chances->chunk(500) as $chunk) {
            TrafficGoalChance::query()->insert($chunk->map(fn (object $row): array => ['run_id' => $run->id, ...(array) $row])->values()->all());
        }

        return [$goal->id => (int) $before->goals[$goal->id]];
    }

    /** @param  list<int>  $goals */
    private function forget(TrafficChanceRun $run, array $goals): void
    {
        if ($goals !== []) {
            DB::transaction(function () use ($run, $goals): void {
                TrafficGoalChance::query()->where('run_id', $run->id)->whereIn('goal_id', $goals)->delete();
                $run->forceFill(['goals' => array_diff_key($run->goals ?? [], array_flip($goals))])->save();
            });
        }
    }

    /** @return list<array<string, mixed>> none of a goal that can no longer be counted */
    private function cells(PricedGoal $priced, CarbonImmutable $matured): array
    {
        try {
            $goal = $priced->goal->counts();
        } catch (InvalidFunnelException) {
            return [];
        }

        return $this->sample->rows($goal, $matured) ?? throw new RuntimeException('The steps of the visits stopped being read while a goal was counted.');
    }

    private function keepLatest(): void
    {
        $oldest = TrafficChanceRun::query()->whereNotNull('goals_counted_at')->orderByDesc('id')->skip(self::RUNS_KEPT)->take(1)->value('id');

        if ($oldest !== null) {
            TrafficGoalChance::query()->where('run_id', '<=', $oldest)->delete();
        }
    }
}
