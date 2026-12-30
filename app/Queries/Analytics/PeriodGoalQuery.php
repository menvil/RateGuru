<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\AnalyticsMoment;
use App\Models\GameAttempt;
use App\Models\GameTrafficPeriod;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Traffic\Reports\ReportPeriod;
use Carbon\CarbonImmutable;

/**
 * How many of the visitors a traffic period gave each version reached a goal
 * of Analytics → Funnels, counted from their start of the game
 * (FunnelDefinition::fromGame()): a visitor counts once, by any play begun
 * on their assignment while the period ran, whatever they did it on later —
 * as the period's other figures count them (GameMetricsQuery::periodFunnel()).
 * A play is known here by the visit it was recorded on, and by its version:
 * one begun on no recorded visit reaches nothing. Every value bound.
 */
final readonly class PeriodGoalQuery implements RawSqlPersistenceBoundary
{
    public function __construct(private FunnelQuery $funnels) {}

    /**
     * @param  FunnelDefinition  $goal  begun by a start of the period's game
     * @return array<int, int>|null by version, those nobody reached it in left out; null until the moments can be read
     */
    public function reached(GameTrafficPeriod $period, FunnelDefinition $goal, CarbonImmutable $now): ?array
    {
        $finished = $this->funnels->finished($goal, self::days($period, $now));

        if ($finished === null) {
            return null;
        }

        // The version is the start's own: two plays of one visit can be of two.
        $starts = AnalyticsMoment::query()->fromSub($finished, 'f')
            ->join('analytics_moments as start', 'start.id', '=', 'f.id')
            ->select(['start.visit_id', 'start.version_id'])->distinct();

        return GameAttempt::query()
            ->joinSub($starts, 's', fn ($join) => $join->on('s.visit_id', '=', 'game_attempts.traffic_visit_id')->on('s.version_id', '=', 'game_attempts.version_id'))
            ->join('game_assignments', 'game_assignments.id', '=', 'game_attempts.assignment_id')
            ->where('game_assignments.period_id', $period->id)
            ->groupBy('game_assignments.version_id')
            ->select('game_assignments.version_id')
            ->selectRaw('COUNT(DISTINCT game_assignments.id) AS reached', [])
            ->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->version_id => (int) $row->reached])->all();
    }

    /** The days the period ran, today's the last while it runs. */
    private static function days(GameTrafficPeriod $period, CarbonImmutable $now): AnalyticsPeriod
    {
        $from = $period->started_at->utc()->startOfDay();
        $to = ($period->ended_at ?? $now)->utc()->startOfDay();
        $kept = (int) $from->diffInDays($now->utc()->startOfDay(), true) + 1;

        return AnalyticsPeriod::read(ReportPeriod::CUSTOM, $from->toDateString(), $to->toDateString(), $now, $kept, $kept);
    }
}
