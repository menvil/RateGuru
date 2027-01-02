<?php

namespace App\Queries\Traffic;

use App\Models\TrafficChanceRun;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Support\Traffic\Worth\ChanceTable;
use App\Support\Traffic\Worth\Slice;
use App\Support\Traffic\Worth\SliceWorth;

/**
 * What a slice's steps are worth at a set of prices, by the goals it gives a
 * price and the chances of the last run that has the goals'. Before any has,
 * an account is worth its price, and every step on the way to it nothing.
 */
final class SliceWorthQuery
{
    public function __construct(private readonly PricedGoalsQuery $goals) {}

    /** The last run whose goals were counted; null before any was. */
    public function lastRun(): ?TrafficChanceRun
    {
        return TrafficChanceRun::query()->where('status', 'finished')->whereNotNull('goals_counted_at')->orderByDesc('id')->first();
    }

    public function of(TrafficPriceSet $set, Slice $slice): SliceWorth
    {
        return $this->ofRun($set, $slice, $this->lastRun());
    }

    /** The same of a run read before, for whoever asks of many slices. */
    public function ofRun(TrafficPriceSet $set, Slice $slice, ?TrafficChanceRun $run): SliceWorth
    {
        return new SliceWorth($slice, $run, $this->goals->in($set), $run === null ? [] : $this->goalTables($run, $slice)[0]);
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
