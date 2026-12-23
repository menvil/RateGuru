<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Models\AnalyticsFunnelCell;
use App\Models\AnalyticsPid;
use App\Models\AnalyticsVisit;
use App\Support\Analytics\AnalyticsCellLevel;
use App\Support\Traffic\Reports\TrafficReportFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the cells of one network day's people are written from
 * (RefreshAnalyticsCellsAction, docs/architecture/analytics.md, "The cells of
 * each day's people"): the browsers of that day that enter a set and have no
 * number yet, each with the next one; and the day's cells and accounts at every level
 * (AnalyticsCellLevel), each in one pass over the day's rows — GROUPING SETS,
 * each step's people a roaring bitmap built of their numbers, only the visits
 * whose page ran, as on the tabs; and beside them what the paid clicks were,
 * every one, their pages run or not, what the figures leave out; each post's
 * people of the day; the day's accounts by the post their session opened
 * first; and what a registration funnel reads besides the people it counts
 * in each cell — each step's people of the day's visits no crawler made, whole,
 * by opener and by the reasons refused, and the people of each post landed
 * on. PostgreSQL with the roaringbitmap extension only: the action asks
 * the gate first.
 */
final class AnalyticsCellsQuery implements RawSqlPersistenceBoundary
{
    /** @var array<string, string> each step's people, as the test of a visit whose page ran */
    private const array PEOPLE = [
        'visitors' => 'v.opened',
        'new_visitors' => 'v.opened AND NOT v.known',
        'starters' => 'v.opened AND v.started',
        'completers' => 'v.opened AND v.completed',
        'goal' => 'v.opened AND v.goal',
        'signup_form' => 'v.opened AND v.signup_form',
        'signups' => 'v.opened AND v.signed_up',
        'accounts' => 'v.opened AND v.account',
        'activated' => 'v.opened AND v.activated',
        'voters' => 'v.opened AND v.votes > 0',
        'commenters' => 'v.opened AND v.comments > 0',
        'post_viewers' => 'v.opened AND v.post_viewed',
        'post_voters' => 'v.opened AND v.post_voted',
    ];

    /** @var array<string, bool> the visits a registration funnel counts its people by (RegistrationFunnelQuery), each flag of the row as it must be: the page ran, the browser new, no crawler's */
    private const array LANDED = ['opened' => true, 'known' => false, 'crawler' => false];

    /** @var array<string, array{0: string, 1: string, 2: bool|int}> each step a registration funnel counts, on a visit no crawler made, its page run or not: a column of its row compared with a constant */
    private const array FUNNEL_STEPS = [
        'auth_opened' => ['auth_opened', '=', true],
        'register_form' => ['register_form', '=', true],
        'signup_submitted' => ['signup_submitted', '=', true],
        'social_started' => ['social_started', '=', true],
        'signed_up' => ['signed_up', '=', true],
        'account' => ['account', '=', true],
        'activated' => ['activated', '=', true],
        'post_viewed' => ['post_viewed', '=', true],
        // A vote on any visit: a guest's waiting for an account counts as a member's does (docs/architecture/guest-votes.md).
        'voted' => ['votes', '>', 0],
        'signup_refused' => ['signup_refused', '=', true],
    ];

    /** @var array<string, int> the level of a funnel cell by the bits of GROUPING(auth_trigger, signup_refusals): a bit set is a column it is not split by */
    private const array FUNNEL_LEVELS = [AnalyticsFunnelCell::DAY => 3, AnalyticsFunnelCell::TRIGGER => 1, AnalyticsFunnelCell::REFUSALS => 2];

    /** @var array<string, string> each sum, over the visits whose page ran */
    private const array SUMS = [
        'visits' => 'COUNT(*) FILTER (WHERE v.opened)',
        'tagged' => 'COUNT(*) FILTER (WHERE v.opened AND v.tagged)',
        'votes' => 'COALESCE(SUM(v.votes) FILTER (WHERE v.opened), 0)',
        'comments' => 'COALESCE(SUM(v.comments) FILTER (WHERE v.opened), 0)',
        'posts' => 'COALESCE(SUM(v.posts_created) FILTER (WHERE v.opened), 0)',
        'spend' => 'COALESCE(SUM(v.spend) FILTER (WHERE v.opened), 0)',
        'spend_estimated' => 'COALESCE(SUM(v.spend) FILTER (WHERE v.opened AND v.spend_estimated), 0)',
        'post_rows' => 'COALESCE(SUM(v.post_rows) FILTER (WHERE v.opened), 0)',
        'post_views' => 'COALESCE(SUM(v.post_views) FILTER (WHERE v.opened), 0)',
        'post_shares' => 'COALESCE(SUM(v.post_shares) FILTER (WHERE v.opened), 0)',
        'attempts' => 'COALESCE(SUM(v.attempts) FILTER (WHERE v.opened), 0)',
        'share_clicks' => 'COALESCE(SUM(v.share_clicks) FILTER (WHERE v.opened), 0)',
        'shared_results' => 'COALESCE(SUM(v.shared_results) FILTER (WHERE v.opened), 0)',
        // Of those visits, how many pages reported what they measured, and of those (VisitQuality) how many were seen,
        // in a driven browser or looking like a person's — and of every one, how many came from a datacenter network.
        'measured_visits' => 'COUNT(*) FILTER (WHERE v.opened AND v.measured)',
        'seen_visits' => 'COUNT(*) FILTER (WHERE v.opened AND v.measured AND v.seen)',
        'automated_visits' => 'COUNT(*) FILTER (WHERE v.opened AND v.measured AND v.automated)',
        'human_like_visits' => 'COUNT(*) FILTER (WHERE v.opened AND v.measured AND v.human_like)',
        'datacenter_visits' => 'COUNT(*) FILTER (WHERE v.opened AND v.datacenter)',
        // Every paid click, its page run or not.
        'paid_clicks' => 'COUNT(*) FILTER (WHERE v.source_id IS NOT NULL)',
        'crawlers' => 'COUNT(*) FILTER (WHERE v.source_id IS NOT NULL AND v.crawler)',
        'never_ran' => 'COUNT(*) FILTER (WHERE v.source_id IS NOT NULL AND NOT v.opened AND NOT v.crawler)',
        'paid_spend' => 'COALESCE(SUM(v.spend) FILTER (WHERE v.source_id IS NOT NULL), 0)',
        'paid_spend_estimated' => 'COALESCE(SUM(v.spend) FILTER (WHERE v.source_id IS NOT NULL AND v.spend_estimated), 0)',
    ];

    /** @return list<string> the columns of a cell, in the order cells() selects them */
    public static function cellColumns(): array
    {
        return ['level', 'network_day', ...AnalyticsCellLevel::KEY_COLUMNS, ...array_keys(self::people()), ...array_keys(self::SUMS)];
    }

    /** @return list<string> the columns of a cell's accounts, in the order accounts() selects them */
    public static function accountColumns(): array
    {
        return ['level', 'network_day', ...AnalyticsCellLevel::KEY_COLUMNS, 'signup_day', 'accounts'];
    }

    /** @return list<string> the columns of a funnel cell, in the order funnelCells() selects them */
    public static function funnelCellColumns(): array
    {
        return ['level', 'network_day', 'auth_trigger', 'signup_refusals', ...array_keys(self::FUNNEL_STEPS)];
    }

    /** @return list<string> the columns landingPostCells() selects, in order */
    public static function landingPostCellColumns(): array
    {
        return ['network_day', 'device', 'landing_key', 'landing_post_id', 'landed'];
    }

    /**
     * The browsers on the day that have no number yet and enter one of its
     * sets — whose page ran, or whose visit no crawler made took a step a
     * registration funnel counts (FUNNEL_STEPS), which counts for a person
     * whose page ran on another day — in their order, each with the next
     * number: one writer at a time (the refresh's lock), so the highest
     * number given is the one to count on from.
     *
     * @return Builder<AnalyticsVisit> visitor_key, pid
     */
    public function freshNumbers(string $day): Builder
    {
        $fresh = AnalyticsVisit::query()
            ->from('analytics_visits as v')
            ->where('v.network_day', $day)
            ->where(fn (Builder $counted) => $counted
                ->where('v.opened', true)
                ->orWhere(fn (Builder $stepped) => $stepped
                    ->where('v.crawler', false)
                    ->where(function (Builder $anyStep): void {
                        foreach (self::FUNNEL_STEPS as [$column, $operator, $value]) {
                            $anyStep->orWhere('v.'.$column, $operator, $value);
                        }
                    })))
            ->whereNotExists(fn ($numbered) => $numbered->from('analytics_pids as p')->whereColumn('p.visitor_key', 'v.visitor_key'))
            ->distinct()
            ->select('v.visitor_key');

        return AnalyticsVisit::query()
            ->fromSub($fresh, 'fresh')
            ->selectRaw('fresh.visitor_key, ? + ROW_NUMBER() OVER (ORDER BY fresh.visitor_key)', [(int) AnalyticsPid::query()->max('pid')]);
    }

    /** @return Builder<AnalyticsVisit> the day's cells at every level, one row a cell with any visit (cellColumns()) */
    public function cells(string $day): Builder
    {
        $columns = [$this->level(), '? AS network_day', ...self::keys()];

        foreach (self::people() as $people => $test) {
            $columns[] = 'rb_build_agg(p.pid) FILTER (WHERE '.$test.')::bytea AS '.$people;
        }

        foreach (self::SUMS as $sum => $expression) {
            $columns[] = $expression.' AS '.$sum;
        }

        return $this->ofDay($day)
            ->selectRaw(implode(', ', $columns), [...$this->levelBindings(), $day])
            ->groupByRaw($this->groupingSets(''), []);
    }

    /** @return Builder<AnalyticsVisit> the day's accounts at every level, by the UTC day each signed up on (accountColumns()) */
    public function accounts(string $day): Builder
    {
        return $this->ofDay($day)
            ->where('v.opened', true)
            ->where('v.account', true)
            ->whereNotNull('v.signup_at')
            ->selectRaw(implode(', ', [
                $this->level(), '? AS network_day', ...self::keys(),
                "TO_CHAR(v.signup_at, 'YYYY-MM-DD') AS signup_day",
                'rb_build_agg(p.pid)::bytea AS accounts',
            ]), [...$this->levelBindings(), $day])
            ->groupByRaw($this->groupingSets(", TO_CHAR(v.signup_at, 'YYYY-MM-DD')"), []);
    }

    /** @return list<string> the columns postCells() selects, in order */
    public static function postCellColumns(): array
    {
        return ['network_day', 'device', 'post_id', 'viewers', 'engaged', 'voters', 'views', 'votes', 'comments'];
    }

    /**
     * Each post's people of the day by device, from the rows of the posts of
     * the day's visits whose page ran (postCellColumns()): those who opened it,
     * of them those who voted on it or commented on it, those who voted on it,
     * and its views, votes and comments — what AnalyticsContentQuery::topPosts()
     * reads of each visit's row of a post.
     *
     * @return Builder<AnalyticsVisit>
     */
    public function postCells(string $day): Builder
    {
        return $this->ofDay($day)
            ->join('traffic_visit_posts as s', 's.visit_id', '=', 'v.id')
            ->where('v.opened', true)
            ->selectRaw(implode(', ', [
                '? AS network_day', 'v.device', 's.post_id',
                'rb_build_agg(p.pid) FILTER (WHERE s.views > 0)::bytea AS viewers',
                'rb_build_agg(p.pid) FILTER (WHERE s.views > 0 AND (s.voted OR s.commented))::bytea AS engaged',
                'rb_build_agg(p.pid) FILTER (WHERE s.voted)::bytea AS voters',
                'COALESCE(SUM(s.views), 0) AS views',
                'COUNT(*) FILTER (WHERE s.voted) AS votes',
                'COUNT(*) FILTER (WHERE s.commented) AS comments',
            ]), [$day])
            ->groupBy('v.device', 's.post_id');
    }

    /** @return list<string> the columns firstPostCells() selects, in order */
    public static function firstPostCellColumns(): array
    {
        return ['network_day', 'device', 'post_id', 'accounts'];
    }

    /**
     * The accounts credited to the day's visits whose page ran, by device and
     * the post their session opened first — no post for those whose session
     * opened none — each set the browsers' numbers (firstPostCellColumns()):
     * what AnalyticsContentQuery::firstPostAccounts() and unattributedAccounts()
     * read of each credited visit's row.
     *
     * @return Builder<AnalyticsVisit>
     */
    public function firstPostCells(string $day): Builder
    {
        return $this->ofDay($day)
            ->where('v.opened', true)
            ->where('v.account', true)
            ->selectRaw('? AS network_day, v.device, v.session_post_id AS post_id, rb_build_agg(p.pid)::bytea AS accounts', [$day])
            ->groupBy('v.device', 'v.session_post_id');
    }

    /**
     * The people of the day's visits no crawler made, their pages run or
     * not, who took each step a registration funnel counts (FUNNEL_STEPS) —
     * a person's steps count on every visit of a period, whatever the visit
     * the funnel counts them by — at three levels in one pass: the day whole,
     * by what opened the sign-in dialog and by the mask of the reasons a
     * sign-up was refused (funnelCellColumns()).
     *
     * @return Builder<AnalyticsVisit>
     */
    public function funnelCells(string $day): Builder
    {
        $columns = [
            'CASE GROUPING(v.auth_trigger, v.signup_refusals) '.implode(' ', array_map(fn (int $bits): string => "WHEN {$bits} THEN ?", self::FUNNEL_LEVELS)).' END AS level',
            '? AS network_day', 'v.auth_trigger', 'v.signup_refusals',
        ];

        foreach (self::FUNNEL_STEPS as $step => [$column, $operator, $value]) {
            $columns[] = 'rb_build_agg(p.pid) FILTER (WHERE v.'.$column.' '.$operator.' '.var_export($value, true).')::bytea AS '.$step;
        }

        // Each set by the day too, a column of one value: a day of no such visit has no cell, as no set of the empty input does.
        return $this->ofDay($day)
            ->where('v.crawler', false)
            ->selectRaw(implode(', ', $columns), [...array_keys(self::FUNNEL_LEVELS), $day])
            ->groupByRaw('GROUPING SETS ((v.network_day), (v.network_day, v.auth_trigger), (v.network_day, v.signup_refusals))', []);
    }

    /**
     * The people a registration funnel counts (LANDED) whose session landed
     * on a post's own page, by device, the session's landing and the post —
     * what no level of the cells is split by (landingPostCellColumns()).
     *
     * @return Builder<AnalyticsVisit>
     */
    public function landingPostCells(string $day): Builder
    {
        $landed = $this->ofDay($day);

        foreach (self::LANDED as $flag => $set) {
            $landed->where('v.'.$flag, $set);
        }

        return $landed
            ->whereNotNull('v.landing_post_id')
            ->selectRaw('? AS network_day, v.device, v.landing_key, v.landing_post_id, rb_build_agg(p.pid)::bytea AS landed', [$day])
            ->groupBy('v.device', 'v.landing_key', 'v.landing_post_id');
    }

    /** @return Builder<AnalyticsVisit> the day's rows with each browser's number, through the arrivals as every traffic report reads a day */
    private function ofDay(string $day): Builder
    {
        $window = new TrafficReportFilter($day, $day);

        return AnalyticsVisit::query()
            ->from('analytics_visits as v')
            ->leftJoin('analytics_pids as p', 'p.visitor_key', '=', 'v.visitor_key')
            ->where('v.network_day', $day)
            ->where('v.arrived_at', '>=', $window->arrivedFrom())
            ->where('v.arrived_at', '<', $window->arrivedBefore());
    }

    /** @return array<string, string> each step's people of a cell (PEOPLE), and the people a registration funnel counts (LANDED), as the test of a visit */
    private static function people(): array
    {
        $landed = array_map(fn (string $flag, bool $set): string => ($set ? '' : 'NOT ').'v.'.$flag, array_keys(self::LANDED), self::LANDED);

        return [...self::PEOPLE, 'landed' => implode(' AND ', $landed)];
    }

    /** @return list<string> every key column of a cell, read from the day's rows, in KEY_COLUMNS' order */
    private static function keys(): array
    {
        return array_map(fn (string $column): string => 'v.'.$column, AnalyticsCellLevel::KEY_COLUMNS);
    }

    /** The level of a cell, by which of its columns it is split by (AnalyticsCellLevel::groupingBits()). */
    private function level(): string
    {
        $cases = array_map(fn (AnalyticsCellLevel $level): string => 'WHEN '.$level->groupingBits().' THEN ?', AnalyticsCellLevel::cases());
        $columns = array_map(fn (string $column): string => 'v.'.$column, AnalyticsCellLevel::GROUPING_COLUMNS);

        return 'CASE GROUPING('.implode(', ', $columns).') '.implode(' ', $cases).' END AS level';
    }

    /** @return list<string> the level of each case of level() */
    private function levelBindings(): array
    {
        return array_map(fn (AnalyticsCellLevel $level): string => $level->value, AnalyticsCellLevel::cases());
    }

    /** Every level's columns, and whatever else each set groups by. */
    private function groupingSets(string $also): string
    {
        $sets = array_map(
            fn (AnalyticsCellLevel $level): string => '('.implode(', ', array_map(fn (string $column): string => 'v.'.$column, $level->columns())).$also.')',
            AnalyticsCellLevel::cases(),
        );

        return 'GROUPING SETS ('.implode(', ', $sets).')';
    }
}
