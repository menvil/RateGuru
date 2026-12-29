<?php

namespace App\Queries\Traffic;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\FunnelStepType;
use App\Models\AnalyticsMoment;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Traffic\Reports\ReportPeriod;
use App\Support\Traffic\Worth\ChanceCalculator;
use App\Support\Traffic\Worth\VisitValue;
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
 * worth two. Nor is a vote that two attempts at three votes share: one that
 * began before the one ending last before it was over doesn't count. Only
 * what a visit had the goal's whole time to bring is asked of it: one held
 * by a paid click, from when the click lets it go. And no visit is asked for
 * what wasn't recorded yet, or isn't kept any more: they count from the day
 * every way to do each step of the goal is (recordedWholeSince()).
 * Conditional sums with every value bound.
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

        $since = $this->funnels->recordedWholeSince($goal, $now);

        if ($since === null) {
            return [];
        }

        $each = AnalyticsMoment::query()
            ->fromSub($finished, 'f')
            ->joinSub($this->sample->visits($now)->select('id'), 'v', 'v.id', '=', 'f.visit_id')
            ->select(['f.person_key', 'f.visit_id', 'f.began_at', 'f.done_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY f.person_key, f.done_at ORDER BY f.t DESC, f.id DESC) AS latest', []);
        $apart = AnalyticsMoment::query()->fromSub($each, 'e')->where('e.latest', 1)->select(['e.visit_id', 'e.began_at'])
            ->selectRaw('LAG(e.done_at) OVER (PARTITION BY e.person_key ORDER BY e.done_at) AS done_before', []);
        $brought = AnalyticsMoment::query()->fromSub($apart, 'a')->distinct()->select('a.visit_id as brought_by')
            ->where(fn (Builder $own): Builder => $own->whereNull('a.done_before')->orWhereColumn('a.began_at', '>', 'a.done_before'));
        $selects = ['COUNT(*) AS visits', 'SUM(CASE WHEN brought_by IS NOT NULL THEN 1 ELSE 0 END) AS accounts'];

        foreach (self::MILESTONES as $step) {
            $selects[] = "SUM(CASE WHEN {$step}_at IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_n";
            $selects[] = "SUM(CASE WHEN {$step}_at IS NOT NULL AND brought_by IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_x";
        }

        $over = $now->subDays(($goal->window->days() ?? 0) + self::beginsWithin($goal));
        $query = $this->sample->matured($now)
            ->where('arrived_at', '>=', CarbonImmutable::parse($since, 'UTC'))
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

    /**
     * How many days after a visit an attempt that counts for it can begin:
     * none of a goal that begins on the visit itself. An account's own steps
     * count for the visit it was signed up from, however long after.
     */
    private static function beginsWithin(FunnelDefinition $goal): int
    {
        return match ($goal->steps[0]->type) {
            FunnelStepType::SignedUp, FunnelStepType::Confirmed => VisitValue::UNPAID_CLOSES_AFTER_DAYS,
            FunnelStepType::Activated, FunnelStepType::FirstPost => VisitValue::UNPAID_CLOSES_AFTER_DAYS + VisitValue::POST_BONUS_DAYS,
            default => 0,
        };
    }
}
