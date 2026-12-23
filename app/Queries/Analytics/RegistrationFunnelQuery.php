<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\SignupRefusal;
use App\Models\AnalyticsCell;
use App\Models\AnalyticsFunnelCell;
use App\Models\AnalyticsLandingPostCell;
use App\Models\AnalyticsVisit;
use App\Support\Analytics\AnalyticsCellLevel;
use App\Support\Analytics\AnalyticsFilter;
use App\Support\Analytics\FunnelLanding;
use App\Support\Analytics\RegistrationFunnel;
use Illuminate\Database\Eloquent\Builder;

/**
 * The registration funnel of a period's new visitors (Analytics → Site
 * engagement): the people — browsers, by their number — with a visit of the
 * period the filter and the landing admit, whose page ran, no member's and
 * no crawler's; and what each did over all their visits of the period, so a
 * sign-up a day after the landing counts. A step counts the people of the
 * steps before it, but for Google or Facebook, which can be started from the
 * sign-in form as well: started signing up is the registration form's email
 * sent, or a provider gone on to. With them, the people of each main step
 * who viewed a post, everyone who signed up by any way, what opened the
 * dialog and why sign-ups were refused. Read from Analytics' own rows
 * (analytics_visits): null until they are ready. One pass a figure, each
 * person summed up first; every value bound.
 *
 * Where the gate allows the cells of each day's people for the funnel
 * (AnalyticsRollupGate::readsFunnelCells()) and the read counts whole days,
 * the same figures come from them: the people who landed as the union of the
 * days' sets of the cells of the coarsest level holding every column the
 * filter and the landing name, or of the posts landed on
 * (analytics_landing_post_cells) for one post; each step's people as the
 * union of the days' sets of the visits no crawler made
 * (analytics_funnel_cells), intersected with them — what a person did counts
 * on every visit of the period, which is the union of its days. A filter or
 * a landing neither holds reads the rows.
 */
final class RegistrationFunnelQuery implements RawSqlPersistenceBoundary
{
    /** @var list<string> what a person did, as a flag of each person's rows and a set of the funnel cells' */
    private const array DID = ['auth_opened', 'register_form', 'signup_submitted', 'social_started', 'signed_up', 'account', 'activated', 'post_viewed', 'voted'];

    /** @var list<string> the columns the cells of the posts landed on are split by besides the post */
    private const array LANDING_POST_COLUMNS = ['device', 'landing_key'];

    /** The empty set. */
    private const string NOBODY = 'rb_build(ARRAY[]::integer[])';

    public function __construct(private readonly AnalyticsRollupGate $gate) {}

    public function read(AnalyticsFilter $filter, FunnelLanding $landing): ?RegistrationFunnel
    {
        if (! $this->gate->reads()) {
            return null;
        }

        $landed = $this->landedOfCells($filter, $landing);

        return $landed === null ? $this->readRows($filter, $landing) : $this->readCells($filter, $landed);
    }

    /**
     * The posts the period's new visitors landed on most, by the people who
     * landed on each, the most first, then by the post — what the funnel's
     * landing can be narrowed to.
     *
     * @return array<int, int> people by post
     */
    public function landingPosts(AnalyticsFilter $filter, int $limit): array
    {
        if (! $this->gate->reads()) {
            return [];
        }

        $posts = $this->readsLandingPostCells($filter)
            ? FunnelLanding::anyPost()->narrow($this->ofCells(AnalyticsLandingPostCell::query(), $filter))
                ->select('landing_post_id')
                ->selectRaw('COALESCE(rb_cardinality(rb_or_agg(landed::roaringbitmap)), 0) AS people', [])
            : $this->landed($filter, FunnelLanding::anyPost())
                ->whereNotNull('landing_post_id')
                ->reorder()
                ->select('landing_post_id')
                ->selectRaw('COUNT(DISTINCT visitor_key) AS people', []);

        return $posts
            ->groupBy('landing_post_id')
            ->orderByDesc('people')
            ->orderBy('landing_post_id')
            ->limit($limit)
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->landing_post_id => (int) $row->people])
            ->all();
    }

    /**
     * The steps, each as what a person must have done on some visit of the
     * period: every one of a list, and of a list of lists any one of them.
     *
     * @return array<string, list<string|list<list<string>>>> by step (RegistrationFunnel::STEPS but landed)
     */
    private static function steps(): array
    {
        $started = ['auth_opened', [['register_form', 'signup_submitted'], ['social_started']]];
        $signedUp = [...$started, 'signed_up'];
        $confirmed = [...$signedUp, 'account'];

        return [
            'opened' => ['auth_opened'],
            'register_form' => ['auth_opened', 'register_form'],
            'started' => $started,
            'sent_email' => ['auth_opened', 'register_form', 'signup_submitted'],
            'started_social' => ['auth_opened', 'social_started'],
            'signed_up' => $signedUp,
            'confirmed' => $confirmed,
            'activated' => [...$confirmed, 'activated'],
        ];
    }

    /**
     * Every figure of the funnel but the openers and the reasons, as what the
     * people who landed did, by its name: those who landed, each step's people
     * (steps()), those of each main step who viewed a post, those who signed
     * up by any way, those who voted and those who signed up having voted.
     *
     * @return array<string, list<string|list<list<string>>>>
     */
    private static function figures(): array
    {
        $steps = self::steps();
        $main = ['landed' => [], ...array_intersect_key($steps, array_flip(RegistrationFunnel::MAIN_STEPS))];
        $figures = ['landed' => [], ...$steps];

        foreach ($main as $step => $did) {
            $figures['viewed_'.$step] = [...$did, 'post_viewed'];
        }

        return [...$figures, 'signed_up_any' => ['signed_up'], 'voted' => ['voted'], 'signed_up_voted' => [...$steps['signed_up'], 'voted']];
    }

    /**
     * @param  array<string, mixed>  $row  every figure (figures()), by its name, as read
     * @param  array<string, int>  $triggers  people by what opened the dialog
     * @param  array<string, int>  $refusals  people by reason refused
     */
    private static function funnel(array $row, array $triggers, array $refusals): RegistrationFunnel
    {
        $counts = array_map(fn (string $figure): int => (int) ($row[$figure] ?? 0), array_combine(array_keys(self::figures()), array_keys(self::figures())));
        $steps = array_keys(self::steps());

        return new RegistrationFunnel(
            ['landed' => $counts['landed'], ...array_combine($steps, array_map(fn (string $step): int => $counts[$step], $steps))],
            array_combine(RegistrationFunnel::MAIN_STEPS, array_map(fn (string $step): int => $counts['viewed_'.$step], RegistrationFunnel::MAIN_STEPS)),
            $counts['signed_up_any'],
            $triggers,
            $refusals,
            voted: $counts['voted'],
            signedUpVoted: $counts['signed_up_voted'],
        );
    }

    private function readRows(AnalyticsFilter $filter, FunnelLanding $landing): RegistrationFunnel
    {
        $people = $this->landed($filter, $landing);

        $persons = $this->period($filter)
            ->whereIn('visitor_key', $people)
            ->groupBy('visitor_key')
            ->select('visitor_key')
            ->selectRaw(implode(', ', [
                ...array_map(
                    fn (string $flag): string => "MAX(CASE WHEN {$flag} THEN 1 ELSE 0 END) AS {$flag}",
                    array_values(array_diff(self::DID, ['voted'])),
                ),
                // A vote on any visit: a guest's waiting for an account counts as a member's does (docs/architecture/guest-votes.md).
                'MAX(CASE WHEN votes > 0 THEN 1 ELSE 0 END) AS voted',
            ]), []);

        $sums = array_map(
            fn (string $figure, array $did): string => 'SUM(CASE WHEN '.self::onRows($did).' THEN 1 ELSE 0 END) AS '.$figure,
            array_keys(self::figures()),
            self::figures(),
        );

        return self::funnel(
            (array) AnalyticsVisit::query()->fromSub($persons, 'persons')->selectRaw(implode(', ', $sums), [])->toBase()->first(),
            $this->triggers($filter, $people),
            $this->refusals($filter, $people),
        );
    }

    /**
     * The funnel from the cells: one read of the people who landed and of
     * each step's people of the period, every figure the size of an
     * intersection and union of them.
     *
     * @param  Builder<AnalyticsCell>|Builder<AnalyticsLandingPostCell>  $landed  the people who landed, one set (landedOfCells())
     */
    private function readCells(AnalyticsFilter $filter, Builder $landed): RegistrationFunnel
    {
        $did = $this->ofDays(AnalyticsFunnelCell::query(), $filter, AnalyticsFunnelCell::DAY)
            ->selectRaw(implode(', ', array_map(fn (string $step): string => 'COALESCE(rb_or_agg('.$step.'::roaringbitmap), '.self::NOBODY.') AS '.$step, self::DID)), []);

        $sizes = array_map(
            fn (string $figure, array $did): string => 'rb_cardinality('.self::ofSets($did).') AS '.$figure,
            array_keys(self::figures()),
            self::figures(),
        );

        return self::funnel(
            (array) AnalyticsCell::query()->fromSub($landed, 'landed')->crossJoinSub($did, 'did')->selectRaw(implode(', ', $sizes), [])->toBase()->first(),
            $this->triggersOfCells($filter, $landed),
            $this->refusalsOfCells($filter, $landed),
        );
    }

    /**
     * What a person did (steps()), as a test of their flags summed up over the rows.
     *
     * @param  list<string|list<list<string>>>  $did
     */
    private static function onRows(array $did): string
    {
        $tests = array_map(
            fn (string|array $one): string => is_string($one)
                ? "{$one} = 1"
                : '('.implode(' OR ', array_map(fn (array $all): string => '('.self::onRows($all).')', $one)).')',
            $did,
        );

        return $tests === [] ? '1 = 1' : implode(' AND ', $tests);
    }

    /**
     * What a person did (steps()), as the set of the people given who did it
     * — those who landed unless others are — the intersection of theirs with
     * each step's people, a union for any one of several.
     *
     * @param  list<string|list<list<string>>>  $did
     */
    private static function ofSets(array $did, string $of = 'landed.landed'): string
    {
        foreach ($did as $one) {
            $of = 'rb_and('.$of.', '.(is_string($one) ? 'did.'.$one : self::anyOf($one)).')';
        }

        return $of;
    }

    /** @param  list<list<string>>  $any  the people who did every one of any list */
    private static function anyOf(array $any): string
    {
        $sets = array_map(fn (array $all): string => self::ofSets(array_slice($all, 1), 'did.'.$all[0]), $any);

        return array_reduce(array_slice($sets, 1), fn (string $union, string $set): string => 'rb_or('.$union.', '.$set.')', $sets[0]);
    }

    /**
     * The people what opened the dialog brought, each under every opener of their visits.
     *
     * @param  Builder<AnalyticsVisit>  $people
     * @return array<string, int>
     */
    private function triggers(AnalyticsFilter $filter, Builder $people): array
    {
        return $this->period($filter)
            ->whereIn('visitor_key', $people)
            ->where('auth_opened', true)
            ->whereNotNull('auth_trigger')
            ->groupBy('auth_trigger')
            ->orderBy('auth_trigger')
            ->select('auth_trigger')
            ->selectRaw('COUNT(DISTINCT visitor_key) AS people', [])
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->auth_trigger => (int) $row->people])
            ->all();
    }

    /**
     * The same from the cells: the people who landed among those each opener
     * brought on the days of the period, the openers that brought none of them
     * left out.
     *
     * @param  Builder<AnalyticsCell>|Builder<AnalyticsLandingPostCell>  $landed
     * @return array<string, int>
     */
    private function triggersOfCells(AnalyticsFilter $filter, Builder $landed): array
    {
        // The people who landed as a subquery of no outer column: read once, whatever the openers.
        return $this->ofDays(AnalyticsFunnelCell::query(), $filter, AnalyticsFunnelCell::TRIGGER)
            ->whereNotNull('auth_trigger')
            ->groupBy('auth_trigger')
            ->orderBy('auth_trigger')
            ->select('auth_trigger')
            ->selectRaw('COALESCE(rb_and_cardinality(('.$landed->toSql().'), rb_or_agg(auth_opened::roaringbitmap)), 0) AS people', $landed->getBindings())
            ->toBase()
            ->get()
            ->filter(fn (object $row): bool => (int) $row->people > 0)
            ->mapWithKeys(fn (object $row): array => [(string) $row->auth_trigger => (int) $row->people])
            ->all();
    }

    /**
     * The people refused for each reason, each under every reason they met; reasons nobody met left out.
     *
     * @param  Builder<AnalyticsVisit>  $people
     * @return array<string, int>
     */
    private function refusals(AnalyticsFilter $filter, Builder $people): array
    {
        $counts = [];
        $bindings = [];

        foreach (SignupRefusal::cases() as $refusal) {
            $counts[] = "COUNT(DISTINCT CASE WHEN (signup_refusals & ?) <> 0 THEN visitor_key END) AS {$refusal->value}";
            $bindings[] = $refusal->bit();
        }

        $row = (array) $this->period($filter)
            ->whereIn('visitor_key', $people)
            ->where('signup_refused', true)
            ->selectRaw(implode(', ', $counts), $bindings)
            ->toBase()
            ->first();

        return self::refused($row);
    }

    /**
     * The same from the cells: the people who landed among those refused for
     * each reason on the days of the period — the union of the cells of every
     * mask of reasons that holds it.
     *
     * @param  Builder<AnalyticsCell>|Builder<AnalyticsLandingPostCell>  $landed
     * @return array<string, int>
     */
    private function refusalsOfCells(AnalyticsFilter $filter, Builder $landed): array
    {
        $unions = [];
        $sizes = [];
        $bindings = [];

        foreach (SignupRefusal::cases() as $refusal) {
            $unions[] = 'COALESCE(rb_or_agg(signup_refused::roaringbitmap) FILTER (WHERE (signup_refusals & ?) <> 0), '.self::NOBODY.') AS '.$refusal->value;
            $sizes[] = 'rb_and_cardinality(landed.landed, refused.'.$refusal->value.') AS '.$refusal->value;
            $bindings[] = $refusal->bit();
        }

        $refused = $this->ofDays(AnalyticsFunnelCell::query(), $filter, AnalyticsFunnelCell::REFUSALS)->selectRaw(implode(', ', $unions), $bindings);

        $row = (array) AnalyticsCell::query()
            ->fromSub($landed, 'landed')
            ->crossJoinSub($refused, 'refused')
            ->selectRaw(implode(', ', $sizes), [])
            ->toBase()
            ->first();

        return self::refused($row);
    }

    /**
     * @param  array<string, mixed>  $row  the people refused, by reason
     * @return array<string, int> by reason, in their order, those nobody met left out
     */
    private static function refused(array $row): array
    {
        return array_filter(
            array_combine(array_map(fn (SignupRefusal $refusal): string => $refusal->value, SignupRefusal::cases()), array_map(fn (SignupRefusal $refusal): int => (int) ($row[$refusal->value] ?? 0), SignupRefusal::cases())),
            fn (int $people): bool => $people > 0,
        );
    }

    /**
     * The people who landed as one set from the cells — those of the coarsest
     * level holding every column the filter and the landing name, or, for one
     * post, those of the posts landed on — or none when the read takes the
     * rows: the cells aren't read for the funnel, the period cuts a day short,
     * or neither holds the filter's columns.
     *
     * @return Builder<AnalyticsCell>|Builder<AnalyticsLandingPostCell>|null
     */
    private function landedOfCells(AnalyticsFilter $filter, FunnelLanding $landing): ?Builder
    {
        if (! $this->gate->readsFunnelCells() || ! $filter->countsWholeDays()) {
            return null;
        }

        $columns = array_values(array_unique(array_column($filter->conditions(), 0)));

        if ($landing->postId !== null) {
            return array_diff($columns, self::LANDING_POST_COLUMNS) === [] ? $this->union($landing->narrow($this->ofCells(AnalyticsLandingPostCell::query(), $filter))) : null;
        }

        $level = AnalyticsCellLevel::covering($landing->isAnywhere() ? $columns : array_values(array_unique([...$columns, 'landing_key'])));

        return $level === null ? null : $this->union($landing->narrow($this->ofCells(AnalyticsCell::query()->where('level', $level->value), $filter)));
    }

    /** Whether the posts landed on are read from their cells: the cells are read for the funnel, over whole days, and they hold every column the filter names. */
    private function readsLandingPostCells(AnalyticsFilter $filter): bool
    {
        return $this->gate->readsFunnelCells()
            && $filter->countsWholeDays()
            && array_diff(array_column($filter->conditions(), 0), self::LANDING_POST_COLUMNS) === [];
    }

    /**
     * @template TModel of AnalyticsCell|AnalyticsLandingPostCell
     *
     * @param  Builder<TModel>  $cells
     * @return Builder<TModel> the people who landed of the cells given, as one set
     */
    private function union(Builder $cells): Builder
    {
        return $cells->selectRaw('COALESCE(rb_or_agg(landed::roaringbitmap), '.self::NOBODY.') AS landed', []);
    }

    /**
     * @template TModel of AnalyticsCell|AnalyticsLandingPostCell
     *
     * @param  Builder<TModel>  $cells
     * @return Builder<TModel> the cells of the filter's days whose columns hold the filter's values
     */
    private function ofCells(Builder $cells, AnalyticsFilter $filter): Builder
    {
        $cells->whereBetween('network_day', [$filter->fromDay(), $filter->toDay()]);

        foreach ($filter->conditions() as [$column, $value]) {
            $value === null ? $cells->whereNull($column) : $cells->where($column, $value);
        }

        return $cells;
    }

    /**
     * @param  Builder<AnalyticsFunnelCell>  $cells
     * @return Builder<AnalyticsFunnelCell> the funnel cells of a level on the filter's days, whatever else it names: what a person did counts on every visit
     */
    private function ofDays(Builder $cells, AnalyticsFilter $filter, string $level): Builder
    {
        return $cells->where('level', $level)->whereBetween('network_day', [$filter->fromDay(), $filter->toDay()]);
    }

    /**
     * The people the funnel counts: a new visitor's visit of the period the filter and the landing admit, its page run.
     *
     * @return Builder<AnalyticsVisit>
     */
    private function landed(AnalyticsFilter $filter, FunnelLanding $landing): Builder
    {
        $rows = $this->period($filter)->where('opened', true)->where('known', false)->select('visitor_key');

        foreach ($filter->conditions() as [$column, $value]) {
            $value === null ? $rows->whereNull($column) : $rows->where($column, $value);
        }

        return $landing->narrow($rows);
    }

    /** @return Builder<AnalyticsVisit> the rows of the period's visits, a crawler's left out */
    private function period(AnalyticsFilter $filter): Builder
    {
        return AnalyticsVisit::query()
            ->whereBetween('network_day', [$filter->fromDay(), $filter->toDay()])
            ->where('arrived_at', '>=', $filter->arrivedFrom())
            ->where('arrived_at', '<', $filter->arrivedBefore())
            ->where('crawler', false);
    }
}
