<?php

namespace App\Queries\Traffic;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\AnalyticsMoment;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Traffic\Reports\ReportPeriod;
use App\Support\Traffic\Worth\ChanceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The visits the chances of a goal are worked out from: those the chances of
 * an account are (TrafficChanceSampleQuery), told apart the same way, with
 * how many of those that reached each step brought the goal.
 *
 * What was brought is counted from the moments (FunnelQuery::finished()), and
 * each time a goal is reached counts for one visit — of those an attempt that
 * got there began on, the last — so an account two visits led to is never
 * worth two. Only what a visit had the goal's whole time to bring is asked
 * of it: one held by a paid click, from when the click lets it go. And no
 * visit is asked for what nobody recorded yet: they count from the day every
 * step of the goal was. Conditional sums with every value bound.
 */
final class TrafficGoalSampleQuery implements RawSqlPersistenceBoundary
{
    /** The steps the chances of a goal are worked out from, beside opened and the rounds: those of an account, and the account itself. */
    public const array MILESTONES = [...ChanceCalculator::MILESTONES, 'account'];

    public function __construct(private readonly TrafficChanceSampleQuery $sample, private readonly FunnelQuery $funnels) {}

    /**
     * Null until the moments can be read; nothing of a goal with a step
     * nobody took yet.
     *
     * @return list<array<string, mixed>>|null as ChanceCalculator reads them, "accounts" being the visits that brought the goal
     */
    public function rows(FunnelDefinition $goal, CarbonImmutable $now): ?array
    {
        $days = TrafficChanceSampleQuery::DAYS + 1;
        $finished = $this->funnels->finished($goal, AnalyticsPeriod::read(ReportPeriod::CUSTOM, $now->utc()->subDays($days - 1)->toDateString(), $now->utc()->toDateString(), $now, $days, $days));

        if ($finished === null) {
            return null;
        }

        $since = $this->funnels->recordedSince($goal);

        if (in_array(null, $since, true)) {
            return [];
        }

        $each = AnalyticsMoment::query()
            ->fromSub($finished, 'f')
            ->joinSub($this->sample->visits($now)->select('id'), 'v', 'v.id', '=', 'f.visit_id')
            ->select('f.visit_id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY f.person_key, f.done_at ORDER BY f.t DESC, f.id DESC) AS latest', []);
        $brought = AnalyticsMoment::query()->fromSub($each, 'e')->where('e.latest', 1)->distinct()->select('e.visit_id as brought_by');
        $selects = ['COUNT(*) AS visits', 'SUM(CASE WHEN brought_by IS NOT NULL THEN 1 ELSE 0 END) AS accounts'];

        foreach (self::MILESTONES as $step) {
            $selects[] = "SUM(CASE WHEN {$step}_at IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_n";
            $selects[] = "SUM(CASE WHEN {$step}_at IS NOT NULL AND brought_by IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_x";
        }

        $over = $now->subDays($goal->window->days() ?? 0);
        $query = $this->sample->matured($now)
            ->where('arrived_at', '>=', CarbonImmutable::parse(max($since), 'UTC'))
            ->where(fn (Builder $ended): Builder => $ended
                ->where(fn (Builder $paid): Builder => $paid->whereNotNull('holds_until')->where('holds_until', '<=', $over))
                ->orWhere(fn (Builder $unpaid): Builder => $unpaid->whereNull('holds_until')->where('arrived_at', '<=', $over)))
            ->leftJoinSub($brought, 'b', 'b.brought_by', '=', 'traffic_visits.id')
            ->groupBy(...TrafficChanceSampleQuery::KEYS)
            ->select(TrafficChanceSampleQuery::KEYS)
            ->selectRaw(implode(', ', $selects), []);

        // In one order whatever plan the database picks: the same visits give the same cells.
        foreach (TrafficChanceSampleQuery::KEYS as $key) {
            $query->orderBy($key);
        }

        return $query->toBase()->get()->map(fn (object $row): array => (array) $row)->all();
    }
}
