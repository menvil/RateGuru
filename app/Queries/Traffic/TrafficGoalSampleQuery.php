<?php

namespace App\Queries\Traffic;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\FunnelOrder;
use App\Models\AnalyticsMoment;
use App\Models\TrafficVisit;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Traffic\Reports\ReportPeriod;
use App\Support\Traffic\Worth\ChanceCalculator;
use App\Support\Traffic\Worth\GoalTime;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The visits the chances of a goal are worked out from: those the chances of
 * an account are (TrafficChanceSampleQuery), told apart the same way, with
 * how many of those that reached each step brought the goal.
 *
 * What was brought is counted from the moments (FunnelQuery::finished()), and
 * each time a goal is reached counts for one visit — of those an attempt that
 * got there began on, the last, matured or not: it is the one that counts
 * for good — so an account two visits led to is never worth two. Nor is a
 * vote that two attempts at three votes share (timesApart()). Only what a
 * visit had the goal's whole time to bring is asked of it: one held by a paid
 * click, from when the click lets it go. And no visit is asked for what
 * wasn't recorded yet, or isn't kept any more: they count from the day every
 * way to do each step of the goal is (recordedWholeSince()). Conditional sums
 * with every value bound.
 */
final class TrafficGoalSampleQuery implements RawSqlPersistenceBoundary
{
    /** The steps the chances of a goal are worked out from, beside opened and the rounds: those of an account, and the account itself. */
    public const array MILESTONES = [...ChanceCalculator::MILESTONES, 'account'];

    /** How many turns a walk along the times of a person takes at most: MariaDB stops one at a thousand and says nothing. */
    private const int TURNS = 500;

    public function __construct(private readonly TrafficChanceSampleQuery $sample, private readonly FunnelQuery $funnels) {}

    /**
     * Null until the moments can be read; nothing of a goal with a step
     * nobody took yet.
     *
     * @return list<array<string, mixed>>|null as ChanceCalculator reads them, "accounts" being the visits that brought the goal
     */
    public function rows(FunnelDefinition $goal, CarbonImmutable $now): ?array
    {
        $finished = $this->funnels->finished($goal, self::period($now));

        if ($finished === null) {
            return null;
        }

        $since = self::isOutOfReach($goal) ? null : $this->funnels->recordedWholeSince($goal, $now);

        if ($since === null) {
            return [];
        }

        // The sum keeps a planner that expects few attempts from looking up each one's visit by itself: they are read once.
        $brought = self::times($finished, $this->sample->visits($now)->selectRaw('id + 0 AS id', []), $goal)->select('e.visit_id as brought_by')->distinct();
        $selects = ['COUNT(*) AS visits', 'SUM(CASE WHEN brought_by IS NOT NULL THEN 1 ELSE 0 END) AS accounts'];

        foreach (self::MILESTONES as $step) {
            $selects[] = "SUM(CASE WHEN {$step}_at IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_n";
            $selects[] = "SUM(CASE WHEN {$step}_at IS NOT NULL AND brought_by IS NOT NULL THEN 1 ELSE 0 END) AS {$step}_x";
        }

        $over = $now->subDays(GoalTime::days($goal));
        $query = $this->sample->matured($now)
            ->where('arrived_at', '>=', CarbonImmutable::parse($since['any'], 'UTC'))
            ->where(fn (Builder $ended): Builder => $ended
                ->where(fn (Builder $paid): Builder => $paid->whereNotNull('holds_until')->where('holds_until', '<=', $over)->where('arrived_at', '>=', CarbonImmutable::parse($since['held'] ?? $now, 'UTC')))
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
     * The visits these people brought a goal by, matured or not, credited as
     * in the sample, each with the moment it first did and the last that
     * counts for it. Where times can share what they counted, a caller that
     * keeps those it found gives the end of the last of each person: with the
     * votes of the first of them no longer kept, a walk along them all would
     * count others, and theirs again; of any other goal the first is all
     * there is to know.
     *
     * @param  non-empty-list<int>  $persons
     * @param  (Closure(): array<int, int>)|null  $since  asked only where times can share what they counted (lastRecorded())
     * @return array<int, array{first: int, last: int}>|null by visit; null until the moments can be read
     */
    public function broughtBy(FunnelDefinition $goal, array $persons, CarbonImmutable $now, ?Closure $since = null): ?array
    {
        $finished = $this->funnels->finished($goal, self::period($now), array_map(fn (int $person): array => [$person, $person], $persons));

        if ($finished === null) {
            return null;
        }

        $canShare = FunnelQuery::canShare($goal);

        return self::times($finished, $this->sample->visits($now)->select('id'), $goal, $canShare && $since !== null ? $since() : [])
            ->groupBy('e.visit_id')->select('e.visit_id')->selectRaw('MIN(e.done_at) AS reached_at, MAX(e.done_at) AS counted_to', [])
            ->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->visit_id => ['first' => (int) $row->reached_at, 'last' => (int) ($canShare ? $row->counted_to : $row->reached_at)]])->all();
    }

    /**
     * @param  non-empty-list<int>  $persons
     * @return array<int, int> the end of the last time each of them reached the goal, of those counted for a visit it is recorded of
     */
    public function lastRecorded(int $goalId, array $persons): array
    {
        return AnalyticsMoment::query()->whereIn('analytics_moments.person_key', $persons)
            ->join('traffic_visit_goals AS g', 'g.visit_id', '=', 'analytics_moments.visit_id')
            ->where('g.goal_id', $goalId)
            ->groupBy('analytics_moments.person_key')->select('analytics_moments.person_key')->selectRaw('MAX(g.counted_to) AS last_at', [])
            ->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->person_key => CarbonImmutable::parse((string) $row->last_at, 'UTC')->getTimestamp()])->all();
    }

    /** The days whose moments a goal is counted from. */
    private static function period(CarbonImmutable $now): AnalyticsPeriod
    {
        $days = TrafficChanceSampleQuery::DAYS + 1;

        return AnalyticsPeriod::read(ReportPeriod::CUSTOM, $now->utc()->subDays($days - 1)->toDateString(), $now->utc()->toDateString(), $now, $days, $days);
    }

    /**
     * The times a goal was reached that count, each for one visit.
     *
     * @param  Builder<AnalyticsMoment>  $finished
     * @param  Builder<TrafficVisit>  $visits  those that can bring a goal, by id
     * @param  array<int, int>  $since  of these people only the times begun since then
     * @return Builder<AnalyticsMoment> read as "e": visit_id, the visit it counts for, and done_at
     */
    private static function times(Builder $finished, Builder $visits, FunnelDefinition $goal, array $since = []): Builder
    {
        $each = AnalyticsMoment::query()
            ->fromSub($finished, 'f')
            ->joinSub($visits, 'v', 'v.id', '=', 'f.visit_id')
            ->select(['f.person_key', 'f.visit_id', 'f.began_at', 'f.done_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY f.person_key, f.done_at ORDER BY f.began_at DESC, f.id DESC) AS latest', []);
        $times = AnalyticsMoment::query()->fromSub($each, 'e')->where('e.latest', 1);

        foreach ($since as $person => $at) {
            $times->where(fn (Builder $either): Builder => $either->where('e.person_key', '!=', $person)->orWhere('e.began_at', self::after($goal), $at));
        }

        return FunnelQuery::canShare($goal) ? self::timesApart($times, $goal) : $times;
    }

    /**
     * Whether no visit can ever be asked for a goal: by the time one had the
     * whole of the goal's, what tells it was reached isn't read any more.
     */
    public static function isOutOfReach(FunnelDefinition $goal): bool
    {
        $kept = array_any($goal->steps, FunnelQuery::isKeptWithPosts(...)) ? (int) config('traffic.retention_days.visit_details') : TrafficChanceSampleQuery::DAYS;

        return GoalTime::days($goal) >= min($kept, TrafficChanceSampleQuery::DAYS);
    }

    /** How a time has to begin against the end of the one before to share nothing with it. */
    private static function after(FunnelDefinition $goal): string
    {
        return $goal->order === FunnelOrder::InOrder ? '>=' : '>';
    }

    /**
     * Of the times each person reached a goal, those that share nothing they
     * counted: the first, then each that began once the last of these was
     * over. What ended one of steps in order can begin the next — the game
     * gone on to is the one gone on from —, of steps in any order it can't.
     * A row a step of the walk, each beginning where no time before it goes
     * on, so it takes as many turns as the longest run of times that do — or
     * TURNS, where one longer is begun anew after a time that isn't counted,
     * so that none shares anything with one counted before.
     *
     * @param  Builder<AnalyticsMoment>  $times  read as "e": person_key, visit_id, began_at, done_at, no two of a person done at once
     * @return Builder<AnalyticsMoment> read as "e" again: visit_id, the visit each of them counts for, and done_at
     */
    private static function timesApart(Builder $times, FunnelDefinition $goal): Builder
    {
        $after = self::after($goal);
        $anew = 'place % '.self::TURNS.' = 0';
        $times = $times->select(['e.person_key', 'e.visit_id', 'e.began_at', 'e.done_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY e.person_key ORDER BY e.done_at) AS place, LAG(e.done_at) OVER (PARTITION BY e.person_key ORDER BY e.done_at) AS done_before', [])
            ->toBase();
        $walked = 'WITH RECURSIVE times AS ('.$times->toSql().'),'
            ." walk AS (SELECT person_key, place, visit_id, done_at AS over_at, CASE WHEN done_before IS NULL OR began_at {$after} done_before THEN 1 ELSE 0 END AS counts FROM times WHERE done_before IS NULL OR began_at {$after} done_before OR {$anew}"
            ." UNION ALL SELECT n.person_key, n.place, n.visit_id, CASE WHEN n.began_at {$after} w.over_at THEN n.done_at ELSE w.over_at END, CASE WHEN n.began_at {$after} w.over_at THEN 1 ELSE 0 END"
            ." FROM walk AS w JOIN times AS n ON n.person_key = w.person_key AND n.place = w.place + 1 WHERE NOT (n.began_at {$after} n.done_before OR n.{$anew}))"
            .' SELECT visit_id, over_at AS done_at FROM walk WHERE counts = 1';

        return AnalyticsMoment::query()->fromRaw('('.$walked.') AS e', $times->getBindings());
    }
}
