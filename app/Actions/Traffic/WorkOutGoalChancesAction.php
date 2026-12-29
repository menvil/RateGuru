<?php

namespace App\Actions\Traffic;

use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\TrafficChanceRun;
use App\Models\TrafficGoalChance;
use App\Models\TrafficPriceSet;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Traffic\PricedGoalsQuery;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Support\Traffic\Worth\ChanceCalculator;
use App\Support\Traffic\Worth\PricedGoal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Works out the chance of each goal with a price from every step, for the
 * slices the chances of an account are worked out for, and keeps them with
 * the run those are of: what the worth by goals is made of (GoalWorth). A
 * goal is counted at a time — each reads months of moments — and all of them
 * written together. Which goals were asked, and the version each was at, is
 * noted before they are counted, so a goal that can't be isn't tried again
 * until the next night or a change of the goals (wanted()).
 */
final class WorkOutGoalChancesAction
{
    /** How many of the last runs keep theirs: nothing reads those of any but the last. */
    private const int RUNS_KEPT = 3;

    public function __construct(private readonly PricedGoalsQuery $goals, private readonly TrafficGoalSampleQuery $sample, private readonly AnalyticsRollupGate $gate) {}

    /** @return array<int, int> the goals with a price now, each with the version it is at */
    public function wanted(): array
    {
        $wanted = [];

        foreach ($this->goals->in(TrafficPriceSet::current()) as $priced) {
            $wanted[$priced->goal->id] = $priced->goal->lock_version;
        }

        ksort($wanted);

        return $wanted;
    }

    /** How many goals were counted; null when the moments can't be read now, and nothing changed. */
    public function handle(TrafficChanceRun $run, CarbonImmutable $now): ?int
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $priced = $this->goals->in(TrafficPriceSet::current());
        $groups = TrafficPriceSet::query()->findOrFail($run->price_set_id)->country_groups;
        $run->forceFill(['goals' => $this->wanted()])->save();
        $rows = [];

        foreach ($priced as $goal) {
            foreach (ChanceCalculator::calculate($this->cells($goal, $now), $groups, TrafficGoalSampleQuery::MILESTONES) as $row) {
                $rows[] = [
                    'run_id' => $run->id,
                    'goal_id' => $goal->goal->id,
                    'slice_key' => $row['slice']->key(),
                    'step' => $row['step'],
                    'visitors' => $row['visitors'],
                    'reached' => $row['accounts'],
                    'chance' => number_format($row['chance'], 8, '.', ''),
                    'thin' => $row['thin'],
                ];
            }
        }

        DB::transaction(function () use ($run, $rows): void {
            TrafficGoalChance::query()->where('run_id', $run->id)->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                TrafficGoalChance::query()->insert($chunk);
            }

            $run->forceFill(['goals_counted_at' => now()])->save();
        });

        $this->keepLatest();

        return count($priced);
    }

    /** @return list<array<string, mixed>> none of a goal that can no longer be counted */
    private function cells(PricedGoal $priced, CarbonImmutable $now): array
    {
        try {
            return $this->sample->rows($priced->goal->counts(), $now) ?? [];
        } catch (InvalidFunnelException) {
            return [];
        }
    }

    private function keepLatest(): void
    {
        $oldest = TrafficChanceRun::query()->whereNotNull('goals_counted_at')->orderByDesc('id')->skip(self::RUNS_KEPT)->take(1)->value('id');

        if ($oldest !== null) {
            TrafficGoalChance::query()->where('run_id', '<=', $oldest)->delete();
        }
    }
}
