<?php

namespace App\Queries\Traffic;

use App\Models\TrafficChanceRun;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Support\Traffic\Worth\ChanceTable;
use App\Support\Traffic\Worth\PricedGoal;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\SliceWorth;

/**
 * What a slice's steps are worth under a set of prices: by the goals with a
 * price where the set counts by them (TrafficPriceSet::countsByGoals()) and a
 * run has their chances, by the chance of an account otherwise — so while
 * funnels are switched off, too. Everything of one slice is of one run: the
 * last whose goals were counted, or the last there is.
 */
final class SliceWorthQuery
{
    public function __construct(private readonly TrafficWorthQuery $worth, private readonly PricedGoalsQuery $goals) {}

    /** The last run whose goals were counted; null before any was. */
    public function lastGoalRun(): ?TrafficChanceRun
    {
        return TrafficChanceRun::query()->where('status', 'finished')->whereNotNull('goals_counted_at')->orderByDesc('id')->first();
    }

    /**
     * The goals with a price the run read has no chances of as they are now:
     * all of them before any run counted goals.
     *
     * @return list<PricedGoal>
     */
    public function uncounted(TrafficPriceSet $set): array
    {
        $counted = $this->lastGoalRun()->goals ?? [];

        return array_values(array_filter($this->goals->in($set), fn (PricedGoal $priced): bool => ($counted[$priced->goal->id] ?? null) !== $priced->goal->lock_version));
    }

    /**
     * The goals with a price that were counted, with nothing to count them
     * from: worth nothing until there is.
     *
     * @return list<PricedGoal>
     */
    public function withoutChances(TrafficPriceSet $set): array
    {
        $run = $this->lastGoalRun();
        $has = $run === null ? [] : TrafficGoalChance::query()->where('run_id', $run->id)->where('slice_key', Slice::site()->key())->where('step', 'opened')->pluck('goal_id')->all();

        return $run === null ? [] : array_values(array_filter($this->goals->in($set), fn (PricedGoal $priced): bool => isset($run->goals[$priced->goal->id]) && ! in_array($priced->goal->id, $has, true)));
    }

    public function of(TrafficPriceSet $set, Slice $slice): SliceWorth
    {
        return $this->ofRuns($set, $slice, $set->countsByGoals() ? $this->lastGoalRun() : null, fn (): ?TrafficChanceRun => $this->worth->lastRun());
    }

    /**
     * The same of runs read before, for whoever asks of many slices.
     *
     * @param  TrafficChanceRun|null  $goalRun  the last whose goals were counted, for a set that counts by them
     * @param  callable(): (TrafficChanceRun|null)  $lastRun
     */
    public function ofRuns(TrafficPriceSet $set, Slice $slice, ?TrafficChanceRun $goalRun, callable $lastRun): SliceWorth
    {
        if (! $set->countsByGoals() || $goalRun === null) {
            $run = $lastRun();

            return new SliceWorth($slice, $run, $this->worth->table($run, $slice));
        }

        return new SliceWorth($slice, $goalRun, new ChanceTable, $this->goals->in($set), $this->goalTables($goalRun, $slice)[0]);
    }

    /** @return array{0: array<int, ChanceTable>, 1: array<int, int>} each goal's chances in the slice and every one above it, and how many visits the slice's own are of */
    public function goalTables(TrafficChanceRun $run, Slice $slice): array
    {
        $rows = $visits = [];
        $keys = array_map(fn (Slice $candidate): string => $candidate->key(), $slice->chain());

        // Not as models: a visit arriving is valued by them, and there is a row a slice, a step and a goal.
        foreach (TrafficGoalChance::query()->where('run_id', $run->id)->whereIn('slice_key', $keys)->toBase()->get(['goal_id', 'slice_key', 'step', 'visitors', 'chance', 'thin']) as $row) {
            $rows[(int) $row->goal_id][$row->slice_key][$row->step] = ['chance' => (string) $row->chance, 'thin' => (bool) $row->thin];
            $visits[(int) $row->goal_id] = $row->step === 'opened' && $row->slice_key === $slice->key() ? (int) $row->visitors : $visits[(int) $row->goal_id] ?? 0;
        }

        return [array_map(fn (array $chances): ChanceTable => new ChanceTable($chances), $rows), $visits];
    }
}
