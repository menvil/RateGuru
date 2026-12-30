<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\AnalyticsDimension;
use App\Enums\AnalyticsStep;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsVisit;
use App\Models\TrafficVisitStay;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\AnalyticsSource;
use App\Support\Analytics\CampaignKey;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A funnel counted over a period (Growth → Analytics → Funnels) from the
 * moments of each step (analytics_moments).
 *
 * Those who enter did the first step on a day of the period, on a visit the
 * funnel's audience admits. Every time they did is an attempt, followed for
 * as long as the funnel gives; a person counts once, by the attempt that got
 * furthest, the earliest of several.
 *
 * - In order, each step counts at its first moment after the one before it:
 *   another moment, in the same second or later — steps of one second in the
 *   funnel's order. The next moment of a step, and through it of every step
 *   after, is found for all rows at once, from the last step back to the
 *   second: the later the row, the later all of them, so the first of the
 *   rows ahead has the earliest of each. How late a return may be is looked
 *   at only once each step is found: before that, a later attempt at the step
 *   before it would stand in for the first.
 * - In any order, an attempt begins at any step's moment, and counts the
 *   steps from the first one on all done from it to the end of its time.
 * - Within one visit, all of it is one session's, over once nothing of the
 *   funnel was done in it for as long as ends one.
 *
 * One pass over the moments of the funnel's steps, read by their days and
 * sorted by person once: what a figure is split by is read with them, never
 * joined to the attempts afterwards — how many of those there are no planner
 * can tell, and it would look each up on its own. Windows of no one engine's,
 * so the same figures come from each. Read only while the moments are up to
 * date (AnalyticsRollupGate::readsMoments()); every value bound.
 */
final class FunnelQuery implements RawSqlPersistenceBoundary
{
    /** The day counts a visit's network day, which can begin or end this many days beside the UTC day of a moment. */
    private const int DAYS_BESIDE = 1;

    /** In seconds. */
    private const int DAY = 86400;

    /** @var array<string, string|null> the first day each moment was recorded on, as far as it was asked for */
    private array $firstDays = [];

    public function __construct(private readonly AnalyticsRollupGate $gate) {}

    /** Null until the moments can be read. */
    public function figures(FunnelDefinition $funnel, AnalyticsPeriod $period): ?FunnelFigures
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $steps = count($funnel->steps);
        $ordered = $funnel->order === FunnelOrder::InOrder;
        $medians = $ranked = [];

        for ($step = 2; $ordered && $step <= $steps; $step++) {
            // The middle one of an odd count, both of an even one: a missing gap sorts last and is not counted.
            $medians[] = ", AVG(CASE WHEN a.gap_{$step} IS NOT NULL AND 2 * a.place_{$step} BETWEEN a.of_{$step} AND a.of_{$step} + 2 THEN a.gap_{$step} END) AS seconds_{$step}";
            $ranked[] = "ROW_NUMBER() OVER (ORDER BY CASE WHEN b.gap_{$step} IS NULL THEN 1 ELSE 0 END, b.gap_{$step}) AS place_{$step}, COUNT(b.gap_{$step}) OVER () AS of_{$step}";
        }

        $people = $this->people($funnel, $period);
        $row = AnalyticsMoment::query()
            ->fromSub($ranked === [] ? $people : AnalyticsMoment::query()->fromSub($people, 'b')->select('b.*')->selectRaw(implode(', ', $ranked), []), 'a')
            ->selectRaw(self::counts($funnel).implode('', $medians), [])
            ->toBase()
            ->first();

        return self::read((array) $row, $steps);
    }

    /**
     * The same, by what the visit the first step was counted with was: the
     * figures of each value of the dimension, the most people first, at most
     * so many. Steps' times are not told apart. Empty until the moments can
     * be read.
     *
     * @return list<array{values: array<string, int|string|null>, figures: FunnelFigures}>
     */
    public function by(FunnelDefinition $funnel, AnalyticsPeriod $period, AnalyticsDimension $dimension, int $limit): array
    {
        return $this->gate->readsMoments() ? $this->grouped($funnel, $period, $dimension->columns(), $limit) : [];
    }

    /**
     * The same, of the sources named alone, null being the visits from before
     * sources were recorded: each person counted by the attempt they are
     * among everyone, not by the best of those from one of these sources.
     *
     * @param  non-empty-list<string|null>  $sources
     * @return list<array{values: array<string, int|string|null>, figures: FunnelFigures}>
     */
    public function bySources(FunnelDefinition $funnel, AnalyticsPeriod $period, array $sources): array
    {
        return $this->gate->readsMoments() ? $this->grouped($funnel, $period, AnalyticsDimension::Source->columns(), count($sources), $sources) : [];
    }

    /**
     * The same, by the paid source and the campaign the visit came by, the
     * campaign null of a banner or a link, which have none: the figures of
     * every one somebody entered by. Null until the moments can be read.
     *
     * @return list<array{source: int, campaign: int|null, figures: FunnelFigures}>|null
     */
    public function byPaidCampaign(FunnelDefinition $funnel, AnalyticsPeriod $period): ?array
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $paid = [];
        // The clicks of ad networks alone stay so; a funnel of unpaid traffic is asked about paid all the same.
        $funnel = $funnel->among(new FunnelAudience(traffic: FunnelAudience::PAID)) ?? $funnel->withTraffic(FunnelAudience::PAID);

        foreach ($this->grouped($funnel, $period, ['source_key', 'campaign_key'], PHP_INT_MAX) as ['values' => $values, 'figures' => $figures]) {
            $source = AnalyticsSource::paidSourceId((string) $values['source_key']);

            if ($source !== null) {
                $paid[] = ['source' => $source, 'campaign' => $values['campaign_key'] === null ? null : CampaignKey::paidCampaignId((string) $values['campaign_key']), 'figures' => $figures];
            }
        }

        return $paid;
    }

    /**
     * @param  non-empty-list<string>  $columns  of the visit the first step was counted with
     * @param  list<string|null>|null  $only  the values of the first of them to read
     * @return list<array{values: array<string, int|string|null>, figures: FunnelFigures}> of each of their values
     */
    private function grouped(FunnelDefinition $funnel, AnalyticsPeriod $period, array $columns, int $limit, ?array $only = null): array
    {
        $rows = AnalyticsMoment::query()
            ->fromSub($this->people($funnel, $period, $columns), 'a')
            ->when($only !== null, fn (Builder $all): Builder => $all->where(fn (Builder $some): Builder => $some
                ->whereIn('a.'.$columns[0], array_values(array_filter($only ?? [], is_string(...))))
                ->when(in_array(null, $only ?? [], true), fn (Builder $those): Builder => $those->orWhereNull('a.'.$columns[0]))))
            ->groupBy(array_map(fn (string $column): string => 'a.'.$column, $columns))
            ->select(array_map(fn (string $column): string => 'a.'.$column, $columns))
            ->selectRaw(self::counts($funnel), [])
            ->orderByDesc('people_1')
            // The values themselves settle a tie, one not known last: as every engine has it, not each its own way.
            ->orderByRaw(implode(', ', array_map(fn (string $column): string => "CASE WHEN a.{$column} IS NULL THEN 1 ELSE 0 END, a.{$column}", $columns)), [])
            ->limit($limit)
            ->toBase()
            ->get();

        return array_values($rows->map(fn (object $row): array => [
            'values' => array_intersect_key((array) $row, array_flip($columns)),
            'figures' => self::read((array) $row, count($funnel->steps)),
        ])->all());
    }

    /**
     * The first day anything that can be each step was recorded on, whoever
     * did it and in whatever post or game: before it nobody can have got
     * there. Null of a step nothing was recorded of yet.
     *
     * @return non-empty-list<string|null> by step
     */
    public function recordedSince(FunnelDefinition $funnel): array
    {
        return array_map(fn (FunnelStep $step): ?string => $this->firstDay($step->moments()), $funnel->steps);
    }

    /**
     * The first day from which whoever did a step was seen to, whichever way
     * it can be done. Before it some of those who got there read as if they
     * hadn't: what is done with posts, a guest's vote among it, is kept for
     * less long than a member's vote. And of a visit that holds its visitor's
     * browser a return is seen whole only since the stays under a click are
     * kept. Null while nothing was recorded of a step at all.
     *
     * @return array{any: string, held: string|null}|null of any visit, and of one that holds its browser, null being none yet
     */
    public function recordedWholeSince(FunnelDefinition $funnel, CarbonImmutable $now): ?array
    {
        $since = $this->recordedSince($funnel);

        if (in_array(null, $since, true)) {
            return null;
        }

        $guests = [AnalyticsStep::GuestVoted->value, AnalyticsStep::GuestRated->value];

        foreach ($funnel->steps as $at => $step) {
            if (self::isKeptWithPosts($step)) {
                // Those kept alike tell the day, however seldom this one of them happens; with none left, any there were are gone by now.
                $since[$at] = $this->firstDay(array_intersect($step->moments(), $guests) === [] ? AnalyticsStep::ofPosts() : $guests)
                    ?? max($since[$at], $now->utc()->subDays((int) config('traffic.retention_days.visit_details'))->toDateString());
            }
        }

        $any = max($since);

        if (! in_array(FunnelStepType::CameBack, array_column($funnel->steps, 'type'), true)) {
            return ['any' => $any, 'held' => $any];
        }

        $stays = TrafficVisitStay::query()->toBase()->min('began_at');

        return ['any' => $any, 'held' => $stays === null ? null : max($any, substr((string) $stays, 0, 10))];
    }

    /** Whether a step can be one of what is done with posts, which is kept only for as long as the details of a visit are. */
    public static function isKeptWithPosts(FunnelStep $step): bool
    {
        return array_intersect($step->moments(), AnalyticsStep::ofPosts()) !== [];
    }

    /**
     * Whether two attempts of a person that ended at different moments can
     * have counted one thing they did. Of steps in order, each once, they
     * can't but for one of two kinds: whichever step they shared, they would
     * have gone on alike from there. Nor does it matter that the last can be
     * of the first's kind, as coming back is an arrival too: that the end of
     * one begins the next is no sharing.
     */
    public static function canShare(FunnelDefinition $funnel): bool
    {
        if ($funnel->order === FunnelOrder::AnyOrder || array_any($funnel->steps, fn (FunnelStep $step): bool => $step->times() > 1)) {
            return true;
        }

        $last = count($funnel->steps) - 1;

        foreach ($funnel->steps as $at => $step) {
            foreach (array_slice($funnel->steps, $at + 1, preserve_keys: true) as $later => $other) {
                if (! ($at === 0 && $later === $last) && self::canBeBoth($step, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether one moment can be both steps, as each is narrowed: two posts of their own can't. */
    private static function canBeBoth(FunnelStep $one, FunnelStep $other): bool
    {
        return array_any($one->conditions(), fn (array $mine): bool => array_any($other->conditions(), fn (array $that): bool => array_all(
            array_intersect_key($mine, $that),
            fn (array $values, string $column): bool => array_intersect($values, $that[$column]) !== [],
        )));
    }

    /** @param  list<string>  $moments  any one of them */
    private function firstDay(array $moments): ?string
    {
        foreach ($moments as $moment) {
            if (! array_key_exists($moment, $this->firstDays)) {
                $day = AnalyticsMoment::query()->where('step', $moment)->orderBy('day')->toBase()->value('day');
                $this->firstDays[$moment] = $day === null ? null : substr((string) $day, 0, 10);
            }
        }

        $days = array_filter(array_map(fn (string $moment): ?string => $this->firstDays[$moment], $moments));

        return $days === [] ? null : min($days);
    }

    /**
     * Everyone who entered, a row each: the moment and the visit of the
     * attempt they are counted by, the step it got to, the step their
     * furthest attempt whose time is over got to (0 of none), whether an
     * attempt of theirs still has time, and, of steps in order, the seconds
     * to each from the one before it and the moment of the last — of steps
     * in any order, that of the first.
     *
     * @param  list<string>  $of  the columns of the visit the attempt began on to read as well
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons  only the people whose numbers are from the first to the second of any
     * @return Builder<AnalyticsMoment> person_key, id, t, visit_id, depth, settled, still_open, last_at, gap_2 …, and those columns
     */
    public function people(FunnelDefinition $funnel, AnalyticsPeriod $period, array $of = [], ?array $persons = null): Builder
    {
        $steps = count($funnel->steps);
        $ordered = $funnel->order === FunnelOrder::InOrder;
        $each = $ordered ? $this->inOrder($funnel, $period, $of, $persons) : $this->inAnyOrder($funnel, $period, $of, $persons);
        $gaps = $last = [];

        for ($step = 2; $ordered && $step <= $steps; $step++) {
            $before = $step === 2 ? 'r.t' : 'r.x'.($step - 1);
            $gaps[] = ", CASE WHEN r.depth >= {$step} THEN r.x{$step} - {$before} END AS gap_{$step}";
            $last[] = " WHEN {$step} THEN r.x{$step}";
        }

        $over = self::overBefore($funnel, $period);
        // An attempt's time runs from its first step; a visit's, from the last thing done in it.
        $since = $funnel->window === FunnelWindow::Visit ? 'r.last_t' : 'r.t';
        $counted = AnalyticsMoment::query()
            ->fromSub($each, 'r')
            ->select(array_map(fn (string $column): string => 'r.'.$column, ['person_key', 'id', 't', 'visit_id', 'depth', ...$of]))
            ->selectRaw(
                'ROW_NUMBER() OVER (PARTITION BY r.person_key ORDER BY r.depth DESC, r.t, r.id) AS best'
                    .", MAX(CASE WHEN {$since} <= ? THEN r.depth ELSE 0 END) OVER (PARTITION BY r.person_key) AS settled"
                    .", MAX(CASE WHEN {$since} > ? THEN 1 ELSE 0 END) OVER (PARTITION BY r.person_key) AS still_open"
                    .', '.($last === [] ? 'r.t' : 'CASE r.depth'.implode('', $last).' ELSE r.t END').' AS last_at'
                    .implode('', $gaps),
                [$over, $over],
            );

        return AnalyticsMoment::query()->fromSub($counted, 'c')->where('c.best', 1);
    }

    /**
     * Every attempt that got to the end, a row each: the person, the visit of
     * its first step, and the moments of the first and the last thing it
     * counts. Of steps in any order there is one from each moment of any of
     * them. Attempts can share what they count (canShare()): whoever tells
     * them apart does it by those two moments. Null until the moments can be
     * read.
     *
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons  only the people whose numbers are from the first to the second of any
     * @return Builder<AnalyticsMoment>|null person_key, id, visit_id, began_at, done_at
     */
    public function finished(FunnelDefinition $funnel, AnalyticsPeriod $period, ?array $persons = null): ?Builder
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        $steps = count($funnel->steps);
        $ordered = $funnel->order === FunnelOrder::InOrder;

        return AnalyticsMoment::query()
            ->fromSub($ordered ? $this->inOrder($funnel, $period, [], $persons) : $this->finishedInAnyOrder($funnel, $period, $persons), 'r')
            ->where('r.depth', $steps)
            ->select(['r.person_key', 'r.id', 'r.visit_id', 'r.t as began_at', ($ordered ? 'r.x'.$steps : 'r.done_at').' as done_at']);
    }

    /**
     * Every moment somebody got to a step at, a row each: the person, the
     * moment, and until when the time of an attempt that got there then
     * lasts, the latest of several — or, of one visit, its session, which is
     * all the time there is. The later one is, the later its time ends, or as
     * late. Everyone people() counts at the step has one. Null until the
     * moments can be read.
     *
     * @param  int  $step  from 1
     * @return Builder<AnalyticsMoment>|null person_key, got_at, and until_at or session_id
     */
    public function arrivals(FunnelDefinition $funnel, AnalyticsPeriod $period, int $step): ?Builder
    {
        if (! $this->gate->readsMoments()) {
            return null;
        }

        // The steps after it say nothing of who got to it.
        $funnel = $funnel->upTo(max(FunnelDefinition::FEWEST_STEPS, $step));
        $ordered = $funnel->order === FunnelOrder::InOrder;
        $days = $funnel->window->days();
        $of = $days === null ? ['r.person_key', 'r.session_id'] : ['r.person_key'];
        $got = $ordered && $step === 1 ? 'r.t' : 'r.x'.$step;
        $rows = AnalyticsMoment::query()
            ->fromSub($ordered ? $this->inOrder($funnel, $period, [], null) : $this->eachInAnyOrder($funnel, $period), 'r')
            ->where('r.depth', '>=', $step)
            ->groupBy([...$of, $got])
            ->select([...$of, $got.' as got_at']);

        return $days === null ? $rows : $rows->selectRaw('MAX(r.t) + ? AS until_at', [$days * self::DAY]);
    }

    /**
     * The same, each time somebody got to the end once: by the last begun of
     * the attempts it ends. Of two starts before one end the later brought
     * it, as of two visits the later is credited with a goal.
     *
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons  only the people whose numbers are from the first to the second of any
     * @return Builder<AnalyticsMoment>|null person_key, id, visit_id, began_at, done_at
     */
    public function finishedLast(FunnelDefinition $funnel, AnalyticsPeriod $period, ?array $persons = null): ?Builder
    {
        $finished = $this->finished($funnel, $period, $persons);

        return $finished === null ? null : AnalyticsMoment::query()
            ->fromSub(AnalyticsMoment::query()->fromSub($finished, 'f')
                ->select(['f.person_key', 'f.id', 'f.visit_id', 'f.began_at', 'f.done_at'])
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY f.person_key, f.done_at ORDER BY f.began_at DESC, f.id DESC) AS latest', []), 'e')
            ->where('e.latest', 1)
            ->select(['e.person_key', 'e.id', 'e.visit_id', 'e.began_at', 'e.done_at']);
    }

    /** The people of each step, those of them whose time is over, and who may still get to it: sums over people() read as "a". */
    private static function counts(FunnelDefinition $funnel): string
    {
        $steps = count($funnel->steps);
        $counts = array_map(fn (int $step): string => "SUM(CASE WHEN a.depth >= {$step} THEN 1 ELSE 0 END) AS people_{$step}, SUM(CASE WHEN a.settled >= {$step} THEN 1 ELSE 0 END) AS settled_{$step}, SUM(CASE WHEN a.depth < {$step} AND a.still_open = 1 THEN 1 ELSE 0 END) AS waiting_{$step}", range(1, $steps));

        return implode(', ', $counts);
    }

    /** @param  array<array-key, mixed>  $row */
    private static function read(array $row, int $steps): FunnelFigures
    {
        $places = range(1, $steps);
        $of = fn (string $figure): array => array_map(fn (int $step): int => (int) ($row["{$figure}_{$step}"] ?? 0), $places);
        $seconds = array_map(fn (int $step): ?int => isset($row["seconds_{$step}"]) ? (int) round((float) $row["seconds_{$step}"]) : null, $places);

        return new FunnelFigures($of('people'), $of('settled'), $of('waiting')[$steps - 1], $seconds, $of('waiting'));
    }

    /**
     * Each moment of the first step that enters, with the moment of every
     * step after it and how many of them came in time.
     *
     * @param  list<string>  $of
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons
     * @return Builder<AnalyticsMoment> person_key, id, t, visit_id, x2 …, depth
     */
    private function inOrder(FunnelDefinition $funnel, AnalyticsPeriod $period, array $of, ?array $persons): Builder
    {
        $steps = count($funnel->steps);
        $rows = $this->rows($funnel, $period, $of, $persons);
        $attempt = self::partition($funnel);
        $kept = array_map(fn (string $column): string => 'q.'.$column, self::columns($funnel, $of));
        $is = self::is($funnel);
        $latest = self::latestFirst($funnel);
        $levels = [];

        for ($step = $steps; $step >= 2; $step--) {
            $ahead = range($step, $steps);
            [$before, $values] = self::values($funnel, $step, array_diff($ahead, [$step]));
            $return = $funnel->steps[$step - 1]->returnDays();

            if ($return === null) {
                // From the last row back, all before the row alone: what is ahead of it.
                $over = "OVER (PARTITION BY {$attempt} ORDER BY {$latest} ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING)";
                $next = array_map(fn (int $at): string => "MIN(CASE WHEN {$is[$step]} THEN {$values[$at]} END) {$over} AS x{$at}", $ahead);
                $levels = [...$levels, ...$before, [implode(', ', [...$kept, ...$next]), []]];

                continue;
            }

            // Of a return, the first on a day at least so many after the row's.
            $over = "OVER (PARTITION BY {$attempt} ORDER BY ".self::day('q.t').' DESC RANGE BETWEEN UNBOUNDED PRECEDING AND '.$return[0] * self::DAY.' PRECEDING)';
            $next = array_map(fn (int $at): string => "MIN(CASE WHEN {$is[$step]} THEN {$values[$at]} END) {$over} AS x{$at}", $ahead);
            $levels = [...$levels, ...$before, [implode(', ', [...$kept, ...$next]), []]];
        }

        [$inTime, $bindings] = self::inTime($funnel, 'q.t');
        $depth = $all = [];

        foreach (range(2, $steps) as $step) {
            $last = $funnel->steps[$step - 1]->returnDays()[1] ?? null;
            $soon = $last === null ? '' : ' AND '.self::day("q.x{$step}").' <= '.self::day($step === 2 ? 'q.t' : 'q.x'.($step - 1)).' + '.$last * self::DAY;
            $depth[] = "WHEN NOT (q.x{$step} IS NOT NULL".sprintf($inTime, "q.x{$step}").$soon.') THEN '.($step - 1);
            $all = [...$all, ...$bindings];
        }

        return self::through($rows, $levels)
            ->whereRaw($is[1], [])
            ->select(array_map(fn (string $column): string => 'q.'.$column, ['person_key', 'id', 't', 'visit_id', ...self::last($funnel), ...$of, ...array_map(fn (int $step): string => "x{$step}", range(2, $steps))]))
            ->selectRaw('CASE '.implode(' ', $depth)." ELSE {$steps} END AS depth", $all);
    }

    /**
     * Each moment of the first step that enters, with how many of the steps,
     * from the first one on, were done within the time of each other and of
     * it — the most of the attempts it is the first step of.
     *
     * @param  list<string>  $of
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons
     * @return Builder<AnalyticsMoment> person_key, id, t, visit_id, depth
     */
    private function inAnyOrder(FunnelDefinition $funnel, AnalyticsPeriod $period, array $of, ?array $persons): Builder
    {
        $kept = array_map(fn (string $column): string => 'q.'.$column, self::columns($funnel, $of));
        $levels = [
            ...self::fromEachMoment($funnel, $kept),
            // Of the first step's own moment, the first of it from there on is itself: it is among the attempts it is the first step of.
            [implode(', ', $kept).', MAX(q.reached) OVER (PARTITION BY '.self::partition($funnel).', q.x1) AS depth', []],
        ];

        return self::through($this->rows($funnel, $period, $of, $persons), $levels)->whereRaw(self::is($funnel)[1], [])
            ->select(array_map(fn (string $column): string => 'q.'.$column, ['person_key', 'id', 't', 'visit_id', ...self::last($funnel), ...$of, 'depth']));
    }

    /**
     * Each moment of any step with how far the attempt beginning there got,
     * the moment the last of all its steps was done, and the visit of its
     * first step.
     *
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons
     * @return Builder<AnalyticsMoment> person_key, id, t, visit_id, depth, done_at
     */
    private function finishedInAnyOrder(FunnelDefinition $funnel, AnalyticsPeriod $period, ?array $persons): Builder
    {
        $kept = array_map(fn (string $column): string => 'q.'.$column, self::columns($funnel, []));
        $done = self::latestOf(array_map(fn (int $step): string => "q.x{$step}", range(1, count($funnel->steps))));
        $levels = [
            ...self::fromEachMoment($funnel, $kept, ", {$done} AS done_at"),
            ['q.person_key, q.id, q.t, q.reached AS depth, q.done_at, MAX(CASE WHEN '.self::is($funnel)[1].' AND q.t = q.x1 THEN q.visit_id END) OVER (PARTITION BY '.self::partition($funnel).', q.x1) AS visit_id', []],
        ];

        return self::through($this->rows($funnel, $period, [], $persons), $levels)
            ->select(array_map(fn (string $column): string => 'q.'.$column, ['person_key', 'id', 't', 'visit_id', 'depth', 'done_at']));
    }

    /**
     * Each moment of any step with how far the attempt beginning there got,
     * and the moment each of its steps was done.
     *
     * @return Builder<AnalyticsMoment> person_key, t, x1 …, depth, and last_t and session_id of one visit
     */
    private function eachInAnyOrder(FunnelDefinition $funnel, AnalyticsPeriod $period): Builder
    {
        $kept = array_map(fn (string $column): string => 'q.'.$column, self::columns($funnel, []));
        $steps = array_map(fn (int $step): string => 'x'.$step, range(1, count($funnel->steps)));
        $each = implode('', array_map(fn (string $at): string => $at === 'x1' ? '' : ", q.{$at}", $steps));

        return self::through($this->rows($funnel, $period, [], null), self::fromEachMoment($funnel, $kept, $each))
            ->select(array_map(fn (string $column): string => 'q.'.$column, ['person_key', 't', ...self::last($funnel), ...$steps, 'reached as depth']));
    }

    /**
     * The levels that read, from each moment of any step on, when each step
     * was done next (x1 …) and how many of them, from the first one on, were
     * in time (reached).
     *
     * @param  list<string>  $kept
     * @param  string  $more  read beside them
     * @return non-empty-list<array{0: string, 1: list<int>}>
     */
    private static function fromEachMoment(FunnelDefinition $funnel, array $kept, string $more = ''): array
    {
        $steps = count($funnel->steps);
        $attempt = self::partition($funnel);
        $is = self::is($funnel);
        $levels = $next = [];

        foreach (range(1, $steps) as $step) {
            [$before, $values] = self::values($funnel, $step, []);
            $levels = [...$levels, ...$before];
            $next[] = "MIN(CASE WHEN {$is[$step]} THEN {$values[$step]} END) OVER (PARTITION BY {$attempt} ORDER BY q.t DESC RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS x{$step}";
        }

        [$inTime, $bindings] = self::inTime($funnel, 'q.t');
        $depth = $all = [];

        foreach (range(1, $steps) as $step) {
            $depth[] = "WHEN NOT (q.x{$step} IS NOT NULL".sprintf($inTime, "q.x{$step}").') THEN '.($step - 1);
            $all = [...$all, ...$bindings];
        }

        return [
            ...$levels,
            [implode(', ', [...$kept, ...$next]), []],
            [implode(', ', $kept).', q.x1, CASE '.implode(' ', $depth)." ELSE {$steps} END AS reached{$more}", $all],
        ];
    }

    /**
     * Every moment of any step of the funnel, each with the first of the
     * steps it is one of (place) and, of steps one moment can be several of,
     * each of them (p1 …). Only what the funnel needs: every row is sorted.
     *
     * @param  list<string>  $of
     * @param  non-empty-list<array{0: int, 1: int}>|null  $persons
     * @return Builder<AnalyticsMoment>
     */
    private function rows(FunnelDefinition $funnel, AnalyticsPeriod $period, array $of, ?array $persons): Builder
    {
        [$from, $to] = self::reach($funnel, $period);
        [$enters, $enterBindings] = self::enters($funnel, $period);
        $place = $flags = $placeBindings = $bound = [];

        foreach ([[$enters, $enterBindings], ...array_map(fn (FunnelStep $step): array => self::matches($step), array_slice($funnel->steps, 1))] as $at => [$sql, $bindings]) {
            $step = $at + 1;
            $place[] = "WHEN {$sql} THEN {$step}";
            $flags[] = "CASE WHEN {$sql} THEN 1 ELSE 0 END AS p{$step}";
            $placeBindings = [...$placeBindings, ...$bindings];
            $bound[] = $bindings;
        }

        $columns = self::columns($funnel, $of);
        // Which posts were voted on before is asked of all that is kept, so the period chosen doesn't change it.
        $everFrom = $funnel->window === FunnelWindow::Visit ? [] : self::momentsOf(array_values(array_filter($funnel->steps, fn (FunnelStep $step): bool => $step->times() > 1)));
        // The sum keeps a planner from reading the moments in their people's order, each from wherever it lies, to save sorting them.
        $read = ['m.person_key + 0 AS person_key', 'm.happened_at AS t', 'CASE '.implode(' ', $place).' ELSE 0 END AS place'];
        $bindings = $placeBindings;

        if (self::playsAgain($funnel)) {
            $read[] = 'CASE WHEN m.step = ? THEN 1 ELSE 0 END AS again';
            $bindings[] = AnalyticsStep::GameReplayed->value;
        }

        if (self::overlap($funnel)) {
            // The last of the steps it is one of, too: of one second, the row fewer steps can do with counts for the earlier.
            $read = [...$read, ...$flags, 'CASE '.implode(' ', array_reverse($place)).' ELSE 0 END AS reach'];
            $bindings = [...$bindings, ...$placeBindings, ...array_merge(...array_reverse($bound))];
        }

        $rows = AnalyticsMoment::query()
            ->from('analytics_moments as m')
            ->whereIn('m.step', self::momentsOf($funnel->steps))
            ->where('m.day', '<=', $to)
            ->where(fn (Builder $days): Builder => $days->where('m.day', '>=', $from)->when($everFrom !== [], fn (Builder $ever): Builder => $ever->orWhereIn('m.step', $everFrom)))
            ->when($persons !== null, fn (Builder $query): Builder => $query->where(function (Builder $those) use ($persons): void {
                array_map(fn (array $range): Builder => $those->orWhereBetween('m.person_key', $range), $persons);
            }))
            ->when($funnel->window === FunnelWindow::Visit, fn (Builder $query): Builder => $query->whereNotNull('m.session_id'))
            ->select([
                ...array_map(fn (string $column): string => 'm.'.$column, array_values(array_intersect($columns, ['session_id', 'subject', 'id', 'visit_id']))),
                ...array_map(fn (string $column): string => 'entry.'.$column, $of),
            ])
            ->selectRaw(implode(', ', $read), $bindings);

        if (! $funnel->audience->isEveryone() || $of !== []) {
            $rows->leftJoinSub($this->entries($funnel, $period, $of), 'entry', 'entry.id', '=', 'm.visit_id');
        }

        // Nobody else's, when the first step tells few from many: everyone lands.
        if ($funnel->steps[0]->type !== FunnelStepType::Landed) {
            [$first, $firstBindings] = self::matches($funnel->steps[0], 'first');
            $rows->whereIn('m.person_key', AnalyticsMoment::query()->from('analytics_moments as first')->whereBetween('first.day', [$period->fromDay, $period->toDay])->whereRaw($first, $firstBindings)->select('first.person_key'));
        }

        $placed = AnalyticsMoment::query()->fromSub($rows, 'q')->where('q.place', '>', 0);

        $more = array_filter([
            $funnel->window === FunnelWindow::Visit ? 'MAX(q.t) OVER (PARTITION BY '.self::partition($funnel).') AS last_t' : null,
            // A start stands by its place, but right after a game played again in its second.
            self::playsAgain($funnel) ? '2 * q.place + CASE WHEN q.place = 1 THEN MAX(CASE WHEN q.again = 1 THEN 2 * q.place - 1 ELSE 0 END) OVER (PARTITION BY q.person_key, q.t) ELSE 0 END AS turn' : null,
        ]);

        return $more === [] ? $placed : $placed->select('q.*')->selectRaw(implode(', ', $more), []);
    }

    /**
     * The visits of the audience a first step can be counted with: of a
     * landing the visit itself, on its own day; of any other step maybe an
     * earlier one — the paid click that held the browser, the visit an
     * account is credited to.
     *
     * @param  list<string>  $of
     * @return Builder<AnalyticsVisit>
     */
    private function entries(FunnelDefinition $funnel, AnalyticsPeriod $period, array $of): Builder
    {
        return $funnel->audience->narrow(AnalyticsVisit::query()->from('analytics_visits as v'), 'v')
            ->where('v.network_day', '<=', CarbonImmutable::parse($period->toDay, 'UTC')->addDays(self::DAYS_BESIDE)->toDateString())
            ->when($funnel->steps[0]->type === FunnelStepType::Landed, fn (Builder $visits): Builder => $visits->where('v.network_day', '>=', $period->fromDay))
            ->select(['v.id', ...array_map(fn (string $column): string => 'v.'.$column, $of)]);
    }

    /**
     * What a step's own moment, and those of the steps after it, are at each
     * row that is one: the row's own — or, of a step that takes several
     * different posts, those of the row it is complete with, each post
     * counted at its first of the attempt's rows: the first ever, or in a
     * funnel of one visit the first in it.
     *
     * @param  array<int, int>  $after  the steps after it
     * @return array{0: list<array{0: string, 1: list<int>}>, 1: array<int, string>} the levels that work them out (through()), and each by step
     */
    private static function values(FunnelDefinition $funnel, int $step, array $after): array
    {
        $values = [$step => 'q.t'];

        foreach ($after as $at) {
            $values[$at] = "q.x{$at}";
        }

        $times = $funnel->steps[$step - 1]->times();

        if ($times === 1) {
            return [[], $values];
        }

        $of = self::partition($funnel);
        $is = self::is($funnel)[$step];
        $first = "CASE WHEN {$is} AND ROW_NUMBER() OVER (PARTITION BY {$of}, CASE WHEN {$is} THEN 1 ELSE 0 END, q.subject ORDER BY q.t, q.id) = 1 THEN 1 ELSE 0 END AS first_{$step}";
        $later = $times - 1;
        $latest = self::latestFirst($funnel);
        $complete = array_map(
            fn (int $at, string $value): string => "CASE WHEN q.first_{$step} = 1 THEN LAG({$value}, {$later}) OVER (PARTITION BY {$of}, q.first_{$step} ORDER BY {$latest}) END AS complete_{$step}_{$at}",
            array_keys($values),
            $values,
        );

        return [
            [['q.*, '.$first, []], ['q.*, '.implode(', ', $complete), []]],
            array_combine(array_keys($values), array_map(fn (int $at): string => "q.complete_{$step}_{$at}", array_keys($values))),
        ];
    }

    /**
     * The rows read level by level, each level — what it reads of the one
     * before it, called q — written after that one rather than around it: a
     * step takes up to three, and SQLite, before it grew its parser's stack,
     * gave up on a query some fifteen deep. Each is read once, so an engine
     * plans them as it would the same nested; the last is no level of its
     * own, or PostgreSQL would forget the order its rows come in.
     *
     * @param  Builder<AnalyticsMoment>  $rows
     * @param  non-empty-list<array{0: string, 1: list<int>}>  $levels
     * @return Builder<AnalyticsMoment>
     */
    private static function through(Builder $rows, array $levels): Builder
    {
        $rows = $rows->toBase();
        $named = ['l0 AS ('.$rows->toSql().')'];
        $bindings = array_merge($rows->getBindings(), ...array_column($levels, 1));
        [$last] = array_pop($levels);

        foreach ($levels as $at => [$reads]) {
            $named[] = 'l'.($at + 1)." AS (SELECT {$reads} FROM l{$at} AS q)";
        }

        return AnalyticsMoment::query()->fromRaw('(WITH '.implode(', ', $named)." SELECT {$last} FROM l".count($levels).' AS q) AS q', $bindings);
    }

    /**
     * What a row carries from one step to the one before it: of the rest,
     * what this funnel reads.
     *
     * @param  list<string>  $of
     * @return list<string>
     */
    private static function columns(FunnelDefinition $funnel, array $of): array
    {
        $any = fn (callable $does): bool => array_filter($funnel->steps, $does) !== [];

        return [
            'person_key', 'id', 't', 'visit_id', 'place',
            ...($funnel->window === FunnelWindow::Visit ? ['session_id', 'last_t'] : []),
            ...($any(fn (FunnelStep $step): bool => $step->times() > 1) ? ['subject'] : []),
            ...(self::playsAgain($funnel) ? ['turn'] : []),
            ...(self::overlap($funnel) ? ['reach', ...array_map(fn (int $step): string => "p{$step}", range(1, count($funnel->steps)))] : []),
            ...$of,
        ];
    }

    /** Whether a game played again is one of the steps after its start. */
    private static function playsAgain(FunnelDefinition $funnel): bool
    {
        return $funnel->steps[0]->type === FunnelStepType::GameStarted && in_array(AnalyticsStep::GameReplayed->value, self::momentsOf($funnel->steps), true);
    }

    /** Whether one moment can be of two of the steps: a vote and a vote on one post, landed and came back. */
    private static function overlap(FunnelDefinition $funnel): bool
    {
        return count(self::momentsOf($funnel->steps)) < array_sum(array_map(fn (FunnelStep $step): int => count($step->type->moments()), $funnel->steps));
    }

    /**
     * @param  list<FunnelStep>  $steps
     * @return list<string> the moments any of them is read from, each once
     */
    private static function momentsOf(array $steps): array
    {
        return array_values(array_unique(array_merge([], ...array_map(fn (FunnelStep $step): array => array_map(fn (AnalyticsStep $moment): string => $moment->value, $step->type->moments()), $steps))));
    }

    /** @return non-empty-array<int, string> that a row is one of each step, by its place in the funnel */
    private static function is(FunnelDefinition $funnel): array
    {
        $overlap = self::overlap($funnel);
        $places = range(1, count($funnel->steps));

        return array_combine($places, array_map(fn (int $step): string => $overlap ? "q.p{$step} = 1" : "q.place = {$step}", $places));
    }

    /** Whose steps are one attempt's: a person's, or a person's of one session. */
    private static function partition(FunnelDefinition $funnel): string
    {
        return $funnel->window === FunnelWindow::Visit ? 'q.person_key, q.session_id' : 'q.person_key';
    }

    /**
     * The rows of an attempt the latest first, of one second in the order of
     * the funnel — but for the start a game played again has in the very
     * second that is asked for: that was asked of the play before, whose
     * finish can be of that second too, so the start comes after both.
     */
    private static function latestFirst(FunnelDefinition $funnel): string
    {
        return 'q.t DESC, '.(self::playsAgain($funnel) ? 'q.turn' : 'q.place').' DESC, '.(self::overlap($funnel) ? 'q.reach DESC, ' : '').'q.id DESC';
    }

    /** @return list<string> the session and the last thing done in it, where an attempt is one visit's */
    private static function last(FunnelDefinition $funnel): array
    {
        return $funnel->window === FunnelWindow::Visit ? ['last_t', 'session_id'] : [];
    }

    /**
     * The latest of several moments, none of them missing: no function for it
     * goes by one name on every engine.
     *
     * @param  non-empty-list<string>  $moments
     */
    private static function latestOf(array $moments): string
    {
        $last = array_pop($moments);
        $when = [];

        foreach ($moments as $at => $moment) {
            $when[] = 'WHEN '.implode(' AND ', array_map(fn (string $other): string => "{$moment} >= {$other}", [...array_slice($moments, $at + 1), $last]))." THEN {$moment}";
        }

        return $when === [] ? $last : 'CASE '.implode(' ', $when)." ELSE {$last} END";
    }

    /** The first second of the UTC day a moment is on. */
    private static function day(string $moment): string
    {
        return "({$moment} - {$moment} % ".self::DAY.')';
    }

    /**
     * That a moment is before the end of an attempt's time; nothing of one
     * visit, whose steps are its session's.
     *
     * @return array{0: string, 1: list<int>}
     */
    private static function inTime(FunnelDefinition $funnel, string $from): array
    {
        $days = $funnel->window->days();

        return $days === null ? ['', []] : [" AND %s <= {$from} + ?", [$days * self::DAY]];
    }

    /**
     * The last second an attempt can have begun for its time to be over: of
     * one visit, as long ago as a session lasts with nothing done in it. In
     * any order too it is counted from the first step's moment, of whoever
     * has done everything as of whoever has not: a share is of all who
     * entered by a moment, never of those done sooner alone.
     */
    private static function overBefore(FunnelDefinition $funnel, AnalyticsPeriod $period): int
    {
        $days = $funnel->window->days();

        return $period->now->getTimestamp() - ($days === null ? 60 * (int) config('analytics.session_minutes') : $days * self::DAY);
    }

    /**
     * The first and the last day anything of an attempt can be on.
     *
     * @return array{0: string, 1: string}
     */
    public static function reach(FunnelDefinition $funnel, AnalyticsPeriod $period): array
    {
        $days = ($funnel->window->days() ?? 1) + self::DAYS_BESIDE;
        $before = $funnel->order === FunnelOrder::AnyOrder ? $days : self::DAYS_BESIDE;

        return [
            CarbonImmutable::parse($period->fromDay, 'UTC')->subDays($before)->toDateString(),
            CarbonImmutable::parse($period->toDay, 'UTC')->addDays($days)->toDateString(),
        ];
    }

    /**
     * That a moment is of the first step, on a day of the period and a visit
     * of the audience, and before the moment the period stops at, when it has
     * one.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private static function enters(FunnelDefinition $funnel, AnalyticsPeriod $period): array
    {
        [$sql, $bindings] = self::matches($funnel->steps[0]);
        $sql .= ' AND m.day BETWEEN ? AND ?'.($funnel->audience->isEveryone() ? '' : ' AND entry.id IS NOT NULL');
        $bindings = [...$bindings, $period->fromDay, $period->toDay];

        return $period->arrivedBefore === null ? [$sql, $bindings] : [$sql.' AND m.happened_at < ?', [...$bindings, $period->arrivedBefore->getTimestamp()]];
    }

    /**
     * That a moment is of the step (FunnelStep::conditions()).
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private static function matches(FunnelStep $step, string $of = 'm'): array
    {
        $either = $bindings = [];

        foreach ($step->conditions() as $condition) {
            // A visit its session only went on with, on another page and maybe past midnight, is no return.
            $all = $step->type === FunnelStepType::CameBack && $condition['step'] === [AnalyticsStep::Arrived->value] ? ["({$of}.visit_id IS NULL OR {$of}.session_id = {$of}.visit_id)"] : [];

            foreach ($condition as $column => $values) {
                $all[] = "{$of}.{$column} IN (".implode(', ', array_fill(0, count($values), '?')).')';
                $bindings = [...$bindings, ...$values];
            }

            $either[] = implode(' AND ', $all);
        }

        return [count($either) === 1 ? $either[0] : '(('.implode(') OR (', $either).'))', $bindings];
    }
}
