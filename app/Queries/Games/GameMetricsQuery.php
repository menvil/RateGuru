<?php

namespace App\Queries\Games;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\AccountSignupPlace;
use App\Enums\AfterResult;
use App\Enums\GameAccountOutcome;
use App\Enums\GameAttemptStatus;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\GameOnwardKind;
use App\Enums\TrafficDimension;
use App\Models\AccountAttribution;
use App\Models\AnalyticsPeriodHour;
use App\Models\AnalyticsPeriodHourAccount;
use App\Models\AnalyticsVisit;
use App\Models\GameAnswer;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameEmailCapture;
use App\Models\GameEvent;
use App\Models\TrafficVisit;
use App\Queries\Analytics\AnalyticsGameCellsQuery;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Support\Analytics\GameCellWindow;
use App\Support\Analytics\PeriodVersionFunnel;
use App\Support\Games\Analytics\GameFunnel;
use App\Support\Games\Analytics\GameMetricsScope;
use App\Support\Traffic\Presets\PresetSchema;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;
use LogicException;

/**
 * Reads a game's figures back from what playing it recorded: what Growth →
 * Games → Analytics, the library and Traffic show.
 *
 *  - funnels()      visitors, starts, completions, emails, sign-ups begun,
 *                   accounts, shares, repeat players, and the people the
 *                   flow sent on to a post, the feed, a page or the next game
 *                   and what they did there — on a post, its sign-in form and
 *                   the accounts made there too — attempts and the people
 *                   behind them — in all, or per version, flow or set, or per
 *                   device, country or country group of their visits;
 *  - visitors()     the visitors alone;
 *  - finishers()    the people who finished one of some versions, each once;
 *  - sentToPost()   the people some versions sent on to a post, each once;
 *  - signUpMethods() the people who began signing up, by how;
 *  - reach()        how many started attempts answered each round of a version;
 *  - results()      the completed attempts of a version by result;
 *  - periods()      the attempts started and completed in each traffic period;
 *  - periodFunnel() per traffic period and version, how far the visitors it
 *                   assigned got, what the versions are compared by — and
 *                   periodHour() what each hour of assignments is counted as
 *                   for it;
 *  - library()      per game, the starts, completions, anonymous visitors and
 *                   new accounts of a window.
 *
 * Visitors come from `view` events — anonymous visitors told apart by their
 * cookie's hash, players by their account. Everything else counts the
 * attempts started in the window. The game's own tables know no device or
 * country: those are the recorded visits'. With a device or country in the
 * scope, an attempt counts when the visit it came on (traffic_visit_id) is
 * one the filter admits, and a visitor when they have such a visit of the
 * game — a guest by the browser's hash, a player by a browser they signed up
 * or in on, or by the visit a play of theirs came on — so a play without a
 * recorded visit drops out. Visits are only those the tracker counts
 * (TrafficVisit::scopeTracked()), never a visit to the rest of the site. The aggregates are conditional counts and
 * distinct counts Eloquent has no expression for: the raw SQL is this class's
 * own, the same on PostgreSQL, MariaDB and SQLite but for a moment some
 * minutes on, which each engine writes its own way (minutesAfter()), every
 * value in it bound and every visit column named by TrafficDimension.
 *
 * Where the people of the games' days are kept and read
 * (AnalyticsRollupGate::gameCells()), funnels()' visitors, its attempts with
 * the people behind them, the accounts they signed in and what their events
 * tell — shares, sign-ups begun, the ways on — in all, or split by version,
 * flow or content set, of every device and country, and visitors(), are the
 * cells of the window's days beside the events and attempts of whatever the
 * cells don't cover (AnalyticsGameCellsQuery): the same figures, read without
 * grouping every view, attempt and event of the window by person. Read-only.
 */
final class GameMetricsQuery implements RawSqlPersistenceBoundary
{
    /** What funnels() can split its figures by from the version a row belongs to, and the version column each reads. */
    public const GROUPS = [
        'version' => 'game_versions.id',
        'flow' => 'game_versions.flow_id',
        'set' => 'game_versions.content_set_id',
    ];

    /**
     * What funnels() can split its figures by from the recorded visits
     * behind them — a play's own visit, a visitor's visits of the game — and
     * the dimension naming the visit column each reads; a country group is
     * worked out from the country.
     */
    public const VISIT_GROUPS = [
        'device' => TrafficDimension::Device,
        'country' => TrafficDimension::Country,
        'group' => TrafficDimension::Country,
    ];

    /** Of periodFunnel()'s figures, those each assignment counts in once, and its attempts: what an hour of assignments keeps (analytics_period_hours). */
    public const array PERIOD_HOUR_FIGURES = ['assigned', 'started', 'completed', 'result_viewed', 'emailed', 'goal', 'attempts', 'attempts_completed'];

    /** Every figure of periodFunnel(), in the order each part of its read selects them. */
    private const array PERIOD_FIGURES = [...self::PERIOD_HOUR_FIGURES, 'accounts', 'matured', 'activated'];

    /** How long after a way on sent a visitor to a post what they do there is still the play's, as CreditGameSiteActivityAction credits it. */
    private const int ON_SITE_MINUTES = 30;

    /** @var array<int, CarbonImmutable|null> each game's first `post_sign_in_form`, null for none yet, by game: read once (beforeFirstSignInForm()) */
    private array $firstSignInForms = [];

    /**
     * The events of an attempt funnels() counts people by: shares, sign-ups begun, and the ways on and what came of them.
     *
     * @var list<GameEventType>
     */
    public const array FUNNEL_EVENTS = [
        GameEventType::ShareClicked,
        GameEventType::RegistrationCtaClicked,
        GameEventType::PostOpened,
        GameEventType::PostVoted,
        GameEventType::PostRated,
        GameEventType::FeedVoted,
        GameEventType::Exit,
    ];

    public function __construct(
        private readonly AnalyticsRollupGate $gate,
        private readonly AnalyticsGameCellsQuery $gameCells,
    ) {}

    /**
     * The funnel of the scope, in all (keyed 0) or split by version, flow or
     * content set (keyed by its id), or by the device, country or country
     * group of the recorded visits behind it (keyed by the device, the
     * country — '' where it is not known — or the group's index). A person
     * who saw two versions, or came from two countries, is one visitor in
     * all and one in each row; a play without a recorded visit is in no row
     * of a visit's. The ways on count the people a play's way on sent to a
     * post, the feed, a page or the next game (LeaveGameAction), and those
     * the votes after it were credited to (CreditGameSiteActivityAction).
     * Sent to a post, a person saw its sign-in form when one opened within
     * 30 minutes — `post_sign_in_form` on the play, or, on a play sent on
     * before the game's first such event, `signup_form_at` on the recorded
     * visit it came on, which paid visits had before the event and which any
     * sign-up dialog sets, the feed's too (beforeFirstSignInForm())
     * — or when they signed up on a post within those 30 minutes, which takes
     * the form; signed up there, by an account credited to the play
     * (`signup_place` post); and confirmed, once that account is.
     *
     * @param  list<list<string>>  $countryGroups  split by group: the countries of each group of the price set but the last, which holds every other country and an unknown one
     * @return array<int|string, GameFunnel>
     */
    public function funnels(GameMetricsScope $scope, ?string $by = null, array $countryGroups = []): array
    {
        if ($by !== null && ! array_key_exists($by, self::GROUPS) && ! array_key_exists($by, self::VISIT_GROUPS)) {
            throw new InvalidArgumentException("[{$by}] is not something a game's figures are split by.");
        }

        $split = fn (Builder $query, string $versionColumn, bool $views = false): Builder => $this->grouped($query, $versionColumn, $by, $scope, $countryGroups, $views);
        $cells = $this->cellsWindow($scope, $by);
        $visitors = $this->counts($cells !== null
            ? $this->gameCells->visitors($scope, $by, $cells)
            : $this->visitorCounts($this->grouped($this->viewEvents($scope), 'game_events.version_id', $by, $scope, $countryGroups, true), $scope, $by !== null));
        $person = self::person($scope);
        $attempts = $this->counts($cells !== null
            ? $this->gameCells->attempts($scope, $by, $cells)
            : $this->attemptCounts($this->grouped($this->withConfirmedAccounts($this->attempts($scope)), 'game_attempts.version_id', $by, $scope, $countryGroups, false), $scope, $by !== null));
        // Signed in counts accounts, while a guest is told apart by the browser — two browsers can sign in
        // to one account — so it is read apart from the people above, over the attempts that signed in;
        // the cells keep those accounts beside the people.
        $signedIn = $cells !== null ? $attempts : $this->counts(
            $split($this->attempts($scope)->where('game_attempts.account_outcome', GameAccountOutcome::SignedIn->value), 'game_attempts.version_id')
                ->selectRaw('COUNT(DISTINCT game_attempts.user_id) AS signed_in', []),
        );
        $emails = $this->counts(
            $split($this->cohortJoin(GameEmailCapture::query(), 'game_email_captures.attempt_id', $scope), 'game_attempts.version_id')
                ->selectRaw("COUNT(*) AS emails, COUNT(DISTINCT {$person}) AS emailers", []),
        );
        // A way on is the exit the flow's own way on recorded, on a play it sent there: never the
        // link to the feed every screen has, nor the feed a post no longer published falls back to.
        $wayOn = 'game_events.type = ? AND game_events.step_type = ? AND game_attempts.onward_kind = ?';
        // The cells keep the people of each event, and the attempts shared, beside the people of the attempts.
        $events = $cells !== null ? $attempts : $this->counts(
            $split(
                $this->attemptEvents($scope)->whereIn('game_events.type', array_map(fn (GameEventType $type): string => $type->value, self::FUNNEL_EVENTS)),
                'game_attempts.version_id',
            )->selectRaw(
                "COUNT(DISTINCT CASE WHEN game_events.type = ? THEN game_events.attempt_id END) AS shared,
                COUNT(DISTINCT CASE WHEN game_events.type = ? THEN {$person} END) AS sharers,
                COUNT(DISTINCT CASE WHEN game_events.type = ? THEN {$person} END) AS sign_up_starters,
                COUNT(DISTINCT CASE WHEN game_events.type = ? THEN {$person} END) AS went_to_post,
                COUNT(DISTINCT CASE WHEN game_events.type = ? THEN {$person} END) AS voted_on_post,
                COUNT(DISTINCT CASE WHEN game_events.type = ? THEN {$person} END) AS rated_post,
                COUNT(DISTINCT CASE WHEN {$wayOn} THEN {$person} END) AS went_to_feed,
                COUNT(DISTINCT CASE WHEN game_events.type = ? THEN {$person} END) AS voted_in_feed,
                COUNT(DISTINCT CASE WHEN {$wayOn} THEN {$person} END) AS went_to_page,
                COUNT(DISTINCT CASE WHEN {$wayOn} THEN {$person} END) AS went_to_next_game",
                [
                    GameEventType::ShareClicked->value,
                    GameEventType::ShareClicked->value,
                    GameEventType::RegistrationCtaClicked->value,
                    GameEventType::PostOpened->value,
                    GameEventType::PostVoted->value,
                    GameEventType::PostRated->value,
                    GameEventType::Exit->value, GameOnwardKind::Feed->value, GameOnwardKind::Feed->value,
                    GameEventType::FeedVoted->value,
                    GameEventType::Exit->value, GameOnwardKind::Page->value, GameOnwardKind::Page->value,
                    GameEventType::Exit->value, GameOnwardKind::NextGame->value, GameOnwardKind::NextGame->value,
                ],
            ),
        );
        // From the post to an account, on the plays sent to one: the sign-in form shown within the window —
        // credited as it opens, or, for a play sent on before the game first recorded that, marked on the
        // play's own recorded visit — or an account made on a post within it, which took the form; then
        // those accounts, and the confirmed among them.
        [$windowEnd, $windowBindings] = self::minutesAfter('game_attempts.onward_at', self::ON_SITE_MINUTES);
        [$markedBefore, $markedBindings] = $this->beforeFirstSignInForm($scope->gameId);
        $signedUp = "post_sign_ups.signed_up_at >= game_attempts.onward_at AND post_sign_ups.signed_up_at <= {$windowEnd}";
        $onPost = $this->counts(
            $split($this->postSignIns($scope), 'game_attempts.version_id')->selectRaw(
                "COUNT(DISTINCT CASE WHEN sign_in_forms.id IS NOT NULL
                    OR (form_visits.signup_form_at >= game_attempts.onward_at AND form_visits.signup_form_at <= {$windowEnd}{$markedBefore})
                    OR ({$signedUp}) THEN {$person} END) AS saw_sign_in,
                COUNT(DISTINCT CASE WHEN {$signedUp} THEN {$person} END) AS signed_up,
                COUNT(DISTINCT CASE WHEN {$signedUp} AND post_sign_ups.confirmed_at IS NOT NULL THEN {$person} END) AS confirmed",
                [...$windowBindings, ...$markedBindings, ...$windowBindings, ...$windowBindings, ...$windowBindings],
            ),
        );

        $buckets = array_unique([...array_keys($visitors), ...array_keys($attempts), ...array_keys($signedIn), ...array_keys($emails), ...array_keys($events), ...array_keys($onPost)]);
        sort($buckets);

        if ($by === null) {
            $buckets = [0];
        }

        $funnels = [];

        foreach ($buckets as $bucket) {
            $funnels[$bucket] = new GameFunnel(
                visitors: $visitors[$bucket]['visitors'] ?? 0,
                started: $attempts[$bucket]['started'] ?? 0,
                completed: $attempts[$bucket]['completed'] ?? 0,
                emails: $emails[$bucket]['emails'] ?? 0,
                registered: $attempts[$bucket]['registered'] ?? 0,
                signedIn: $signedIn[$bucket]['signed_in'] ?? 0,
                shared: $events[$bucket]['shared'] ?? 0,
                replayers: $attempts[$bucket]['replayers'] ?? 0,
                starters: $attempts[$bucket]['starters'] ?? 0,
                finishers: $attempts[$bucket]['finishers'] ?? 0,
                emailers: $emails[$bucket]['emailers'] ?? 0,
                sharers: $events[$bucket]['sharers'] ?? 0,
                signUpStarters: $events[$bucket]['sign_up_starters'] ?? 0,
                goalReached: $attempts[$bucket]['goal_reached'] ?? 0,
                goalPeople: $attempts[$bucket]['goal_people'] ?? 0,
                wentToPost: $events[$bucket]['went_to_post'] ?? 0,
                sawSignInOnPost: $onPost[$bucket]['saw_sign_in'] ?? 0,
                signedUpOnPost: $onPost[$bucket]['signed_up'] ?? 0,
                confirmedOnPost: $onPost[$bucket]['confirmed'] ?? 0,
                votedOnPost: $events[$bucket]['voted_on_post'] ?? 0,
                ratedPost: $events[$bucket]['rated_post'] ?? 0,
                wentToFeed: $events[$bucket]['went_to_feed'] ?? 0,
                votedInFeed: $events[$bucket]['voted_in_feed'] ?? 0,
                wentToPage: $events[$bucket]['went_to_page'] ?? 0,
                wentToNextGame: $events[$bucket]['went_to_next_game'] ?? 0,
            );
        }

        return $funnels;
    }

    /** The scope's visitors alone, each person once: what the audience switch counts beside each audience. */
    public function visitors(GameMetricsScope $scope): int
    {
        $cells = $this->cellsWindow($scope, null);

        return $this->counts($cells !== null ? $this->gameCells->visitors($scope, null, $cells) : $this->visitorCounts($this->viewEvents($scope), $scope, false))[0]['visitors'] ?? 0;
    }

    /**
     * The window's days as the people of the games' days give them — what
     * their cells cover and what is read live (GameCellWindow) — when they
     * are kept and read, the figures fit them — in all or split by version,
     * flow or content set, of every device and country — and the window
     * reads some cell. None otherwise: the events and attempts are read, as
     * for a window within a day that is over, which no cell covers.
     */
    private function cellsWindow(GameMetricsScope $scope, ?string $by): ?GameCellWindow
    {
        if (($by !== null && ! array_key_exists($by, self::GROUPS)) || $scope->visits->narrows()) {
            return null;
        }

        $cells = $this->gate->gameCells();
        $window = $cells === null ? null : GameCellWindow::of($scope->from, $scope->to, $cells['through'], $cells['moment'], $cells['changed']);

        return $window !== null && $window->readsCells() ? $window : null;
    }

    /**
     * The people of the scope who finished an attempt of one of the versions
     * given, each person once however many of them they finished: what
     * Email captured is a share of, of the versions that ask for an email.
     *
     * @param  list<int>  $versionIds
     */
    public function finishers(GameMetricsScope $scope, array $versionIds): int
    {
        if ($versionIds === []) {
            return 0;
        }

        return $this->attempts($scope)
            ->whereIn('game_attempts.version_id', $versionIds)
            ->where('game_attempts.status', GameAttemptStatus::Completed->value)
            ->distinct()
            ->count(self::person($scope));
    }

    /**
     * The people of the scope a way on of one of the versions given sent to
     * a post (`post_opened`), each person once however many of them sent
     * them: what Rated the post is a share of, of the versions whose step
     * sending to a post asks for ratings, while another version in view
     * sends there without asking.
     *
     * @param  list<int>  $versionIds
     */
    public function sentToPost(GameMetricsScope $scope, array $versionIds): int
    {
        if ($versionIds === []) {
            return 0;
        }

        return $this->attemptEvents($scope)
            ->where('game_events.type', GameEventType::PostOpened->value)
            ->whereIn('game_attempts.version_id', $versionIds)
            ->distinct()
            ->count(self::person($scope));
    }

    /**
     * How many of the version's attempts started in the scope answered each
     * round, by round index; a round nobody reached is absent.
     *
     * @return array<int, int>
     */
    public function reach(GameMetricsScope $scope, int $versionId): array
    {
        return $this->reachOf($scope, [$versionId])[$versionId] ?? [];
    }

    /**
     * The same of several versions, by version; one nobody answered a round of
     * is absent.
     *
     * @param  list<int>  $versionIds
     * @return array<int, array<int, int>>
     */
    public function reachOf(GameMetricsScope $scope, array $versionIds): array
    {
        $rows = $this->cohortJoin(GameAnswer::query(), 'game_answers.attempt_id', $scope)
            ->whereIn('game_attempts.version_id', $versionIds)
            ->groupBy('game_attempts.version_id', 'game_answers.round_index')
            ->select('game_attempts.version_id', 'game_answers.round_index')
            ->selectRaw('COUNT(*) AS answered', [])
            ->orderBy('game_attempts.version_id')
            ->orderBy('game_answers.round_index')
            ->toBase()
            ->get();

        $reach = [];

        foreach ($rows as $row) {
            $reach[(int) $row->version_id][(int) $row->round_index] = (int) $row->answered;
        }

        return $reach;
    }

    /**
     * How many of the versions' attempts started in the scope got to their
     * result, by version.
     *
     * @param  list<int>  $versionIds
     * @return array<int, int>
     */
    public function resultsSeen(GameMetricsScope $scope, array $versionIds): array
    {
        return $this->attemptEvents($scope)
            ->where('game_events.type', GameEventType::ResultViewed->value)
            ->whereIn('game_attempts.version_id', $versionIds)
            ->groupBy('game_attempts.version_id')
            ->select('game_attempts.version_id')
            ->selectRaw('COUNT(DISTINCT game_events.attempt_id) AS seen', [])
            ->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->version_id => (int) $row->seen])->all();
    }

    /**
     * What each attempt that got to its result did first after it, within
     * half an hour (ON_SITE_MINUTES), by version: what the attempt itself
     * recorded, or another one of the game begun — by the same browser, or by
     * the account a guest was in by then. Of the attempts started in the
     * scope that first got to it over half an hour ago: the others may still
     * do something.
     *
     * @param  list<int>  $versionIds
     * @return array<int, array<string, int>> by version, then by AfterResult; nothing nobody did
     */
    public function afterResult(GameMetricsScope $scope, array $versionIds, CarbonImmutable $now): array
    {
        [$until, $bindings] = self::minutesAfter('MIN(game_events.occurred_at)', self::ON_SITE_MINUTES);
        $seen = $this->attemptEvents($scope)
            ->where('game_events.type', GameEventType::ResultViewed->value)
            ->whereIn('game_attempts.version_id', $versionIds)
            ->groupBy('game_events.attempt_id', 'game_attempts.version_id', 'game_attempts.visitor_hash', 'game_attempts.user_id')
            ->select('game_events.attempt_id', 'game_attempts.version_id', 'game_attempts.visitor_hash', 'game_attempts.user_id')
            ->selectRaw("MIN(game_events.id) AS seen_id, MIN(game_events.occurred_at) AS seen_at, {$until} AS until_at", $bindings);
        // Joined within the half hour alone: not every play somebody ever came back for.
        $first = fn (Closure $join, bool $inner): Builder => GameEvent::query()->fromSub(clone $seen, 'seen')
            ->join('game_events as done', $join, type: $inner ? 'inner' : 'left')
            ->where('seen.seen_at', '<', $now->subMinutes(self::ON_SITE_MINUTES))
            ->groupBy('seen.attempt_id', 'seen.version_id')
            ->select('seen.attempt_id', 'seen.version_id')
            ->selectRaw('MIN(done.id) AS done_id', []);
        $own = $first(fn (JoinClause $join): JoinClause => $join
            ->on('done.attempt_id', '=', 'seen.attempt_id')
            ->on('done.id', '>', 'seen.seen_id')
            ->on('done.occurred_at', '<=', 'seen.until_at')
            // Only these days' of the game, as in attemptEvents(): not every event ever recorded.
            ->where('done.game_id', $scope->gameId)
            ->where('done.occurred_at', '>=', $scope->from)
            ->where(fn (JoinClause $act): JoinClause => $act
                ->whereIn('done.type', array_map(fn (GameEventType $type): string => $type->value, AfterResult::EVENTS))
                ->orWhere(fn (JoinClause $duel): JoinClause => $duel->where('done.type', GameEventType::StepViewed->value)->where('done.step_type', GameFlowStepType::Duel->value))), false);
        $again = fn (string $whose): Builder => $first(fn (JoinClause $join): JoinClause => $join
            ->on("done.{$whose}", '=', "seen.{$whose}")
            ->on('done.id', '>', 'seen.seen_id')
            ->on('done.occurred_at', '<=', 'seen.until_at')
            ->where('done.game_id', $scope->gameId)
            ->where('done.occurred_at', '>=', $scope->from)
            ->where('done.type', GameEventType::Started->value), true);
        $acts = GameEvent::query()->fromSub($own->unionAll($again('user_id'))->when($scope->audience === GameAudience::Anonymous, fn (Builder $all): Builder => $all->unionAll($again('visitor_hash'))), 'acts')
            ->groupBy('acts.attempt_id', 'acts.version_id')
            ->select('acts.attempt_id', 'acts.version_id')
            ->selectRaw('MIN(acts.done_id) AS done_id', []);
        $rows = GameEvent::query()->fromSub($acts, 'acts')
            ->leftJoin('game_events as act', 'act.id', '=', 'acts.done_id')
            ->groupBy('acts.version_id', 'act.type', 'act.step_type')
            ->select('acts.version_id', 'act.type', 'act.step_type')
            ->selectRaw('COUNT(*) AS attempts', [])
            ->toBase()
            ->get();
        $did = [];

        foreach ($rows as $row) {
            $act = AfterResult::of($row->type === null ? null : GameEventType::from((string) $row->type), $row->step_type)->value;
            $did[(int) $row->version_id][$act] = ($did[(int) $row->version_id][$act] ?? 0) + (int) $row->attempts;
        }

        return $did;
    }

    /**
     * The version's attempts started in the scope and completed, by the key
     * of the result each earned.
     *
     * @return array<string, int>
     */
    public function results(GameMetricsScope $scope, int $versionId): array
    {
        $rows = $this->attempts($scope)
            ->where('game_attempts.version_id', $versionId)
            ->where('game_attempts.status', GameAttemptStatus::Completed->value)
            ->whereNotNull('game_attempts.profile_key')
            ->groupBy('game_attempts.profile_key')
            ->select('game_attempts.profile_key')
            ->selectRaw('COUNT(*) AS completed', [])
            ->toBase()
            ->get();

        $results = [];

        foreach ($rows as $row) {
            $results[(string) $row->profile_key] = (int) $row->completed;
        }

        return $results;
    }

    /**
     * Per traffic period of the game, the attempts started from an assignment
     * made in it and how many of those were completed — of one version, when
     * one is named. Periods nobody started in are absent.
     *
     * @return array<int, array{started: int, completed: int}>
     */
    public function periods(int $gameId, ?int $versionId = null): array
    {
        $rows = GameAttempt::query()
            ->join('game_assignments', 'game_assignments.id', '=', 'game_attempts.assignment_id')
            ->where('game_attempts.game_id', $gameId)
            ->when($versionId !== null, fn (Builder $query) => $query->where('game_attempts.version_id', $versionId))
            ->groupBy('game_assignments.period_id')
            ->select('game_assignments.period_id')
            ->selectRaw(
                'COUNT(*) AS started, SUM(CASE WHEN game_attempts.status = ? THEN 1 ELSE 0 END) AS completed',
                [GameAttemptStatus::Completed->value],
            )
            ->toBase()
            ->get();

        $periods = [];

        foreach ($rows as $row) {
            $periods[(int) $row->period_id] = ['started' => (int) $row->started, 'completed' => (int) $row->completed];
        }

        return $periods;
    }

    /**
     * Per traffic period asked for, and per version, how far the visitors the
     * period sent to it got — what Growth → Experiments compares versions by
     * and a game's Analytics badges its periods by. Each visitor is their
     * assignment in that period, counted once whatever they did on it:
     * assigned, started an attempt from it, completed one, reached a result
     * screen, left an email, reached the flow's goal. A visitor assigned again
     * in a later period is that period's there, and stays this one's here.
     * Accounts are the confirmed accounts credited to those attempts, as
     * everywhere else (withConfirmedAccounts); matured are those signed up
     * before `$maturedBefore`, whose seven days to activate are over, and
     * activated those of them that did. Beside them, the attempts started
     * from those assignments and how many of those were completed — every
     * attempt, a replay one more. One query for every period asked for; a
     * version nobody was sent to in a period is absent from it.
     *
     * Every assignment is of one period, one version and one UTC hour, so
     * the hours of a period add up to it: once they are counted
     * (AnalyticsRollupGate::periodHours()), the hours counted come from their
     * sums (analytics_period_hours, and the accounts by the day each signed
     * up on), and the hours since and those changed since they were counted
     * (analytics_dirty_period_hours, read first) from the assignments
     * themselves, the same SQL, all in one read — the same figures as reading
     * every assignment. A cut inside a day, which the accounts kept by their
     * day can't tell, reads every assignment.
     *
     * @param  list<int>  $periodIds
     * @return array<int, array<int, PeriodVersionFunnel>>
     */
    public function periodFunnel(array $periodIds, CarbonImmutable $maturedBefore): array
    {
        if ($periodIds === []) {
            return [];
        }

        $hours = $maturedBefore->utc()->equalTo($maturedBefore->utc()->startOfDay()) ? $this->gate->periodHours() : null;
        $rows = ($hours !== null
            ? GameAssignment::query()
                ->fromSub($this->periodHourParts($periodIds, $maturedBefore, $hours['through'], $hours['changed']), 'parts')
                ->groupBy('parts.period_id', 'parts.version_id')
                ->select('parts.period_id', 'parts.version_id')
                ->selectRaw(implode(', ', array_map(fn (string $figure): string => "SUM(parts.{$figure}) AS {$figure}", self::PERIOD_FIGURES)), [])
            : $this->assignmentFigures(GameAssignment::query()->whereIn('game_assignments.period_id', $periodIds), $maturedBefore)
        )->toBase()->get();
        $periods = [];

        foreach ($rows as $row) {
            $periods[(int) $row->period_id][(int) $row->version_id] = new PeriodVersionFunnel(
                assigned: (int) $row->assigned,
                started: (int) $row->started,
                completed: (int) $row->completed,
                resultViewed: (int) $row->result_viewed,
                emailed: (int) $row->emailed,
                goal: (int) $row->goal,
                accounts: (int) $row->accounts,
                matured: (int) $row->matured,
                activated: (int) $row->activated,
                attempts: (int) $row->attempts,
                attemptsCompleted: (int) $row->attempts_completed,
            );
        }

        return $periods;
    }

    /**
     * What an hour of assignments is counted as (RefreshAnalyticsPeriodHoursAction):
     * per period and version, the figures of periodFunnel() each assignment
     * made in the UTC hour counts in once, and its attempts (PERIOD_HOUR_FIGURES);
     * and the confirmed accounts credited to their attempts by the UTC day
     * each signed up on, with the activated among them — the same rows
     * periodFunnel() reads, so the hours add up to what it reads of every
     * assignment.
     *
     * @return array{figures: list<array<string, int|string>>, accounts: list<array<string, int|string>>}
     */
    public function periodHour(CarbonImmutable $hour): array
    {
        $hour = $hour->utc();
        $assignments = fn (): Builder => GameAssignment::query()
            ->where('game_assignments.assigned_at', '>=', $hour)
            ->where('game_assignments.assigned_at', '<', $hour->addHour());
        $figures = [];

        foreach ($this->assignmentFigures($assignments(), null)->toBase()->get() as $row) {
            $figures[] = ['period_id' => (int) $row->period_id, 'version_id' => (int) $row->version_id, 'assigned_hour' => $hour->toDateTimeString(), ...array_map(fn (string $figure): int => (int) $row->{$figure}, array_combine(self::PERIOD_HOUR_FIGURES, self::PERIOD_HOUR_FIGURES))];
        }

        // One row a confirmed account: an attempt has one at most and an account is credited to one attempt.
        $accounts = [];
        $rows = $this->assignmentRows($assignments())
            ->whereNotNull('credited_accounts.user_id')
            ->select('game_assignments.period_id', 'game_assignments.version_id', 'credited_accounts.signed_up_at', 'credited_accounts.activated_at')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $day = substr((string) $row->signed_up_at, 0, 10);
            $key = "{$row->period_id}|{$row->version_id}|{$day}";
            $accounts[$key] ??= ['period_id' => (int) $row->period_id, 'version_id' => (int) $row->version_id, 'assigned_hour' => $hour->toDateTimeString(), 'signup_day' => $day, 'accounts' => 0, 'activated' => 0];
            $accounts[$key]['accounts']++;
            $accounts[$key]['activated'] += $row->activated_at === null ? 0 : 1;
        }

        return ['figures' => $figures, 'accounts' => array_values($accounts)];
    }

    /**
     * The parts of periodFunnel() once the hours are counted, each selecting
     * PERIOD_FIGURES per period and version, for one outer read to sum: the
     * sums of the hours counted and not changed since, their accounts — the
     * matured those that signed up on a day before the cut's — and the
     * assignments of the hours since and of those changed, read as every
     * assignment is, each changed hour between bound moments.
     *
     * @param  list<int>  $periodIds
     * @param  list<CarbonImmutable>  $changed  the hours counted that changed since
     * @return Builder<AnalyticsPeriodHour>
     */
    private function periodHourParts(array $periodIds, CarbonImmutable $maturedBefore, CarbonImmutable $through, array $changed): Builder
    {
        $unchanged = fn (Builder $query, string $table): Builder => $query
            ->whereIn("{$table}.period_id", $periodIds)
            ->where("{$table}.assigned_hour", '<=', $through)
            ->when($changed !== [], fn (Builder $query): Builder => $query->whereNotIn("{$table}.assigned_hour", $changed))
            ->groupBy("{$table}.period_id", "{$table}.version_id")
            ->select("{$table}.period_id", "{$table}.version_id");
        $none = fn (array $figures): string => implode(', ', array_map(fn (string $figure): string => "0 AS {$figure}", $figures));
        $day = $maturedBefore->utc()->toDateString();

        $hours = $unchanged(AnalyticsPeriodHour::query(), 'analytics_period_hours')->selectRaw(
            implode(', ', array_map(fn (string $figure): string => "SUM({$figure}) AS {$figure}", self::PERIOD_HOUR_FIGURES)).', '.$none(['accounts', 'matured', 'activated']),
            [],
        );
        $accounts = $unchanged(AnalyticsPeriodHourAccount::query(), 'analytics_period_hour_accounts')->selectRaw(
            $none(self::PERIOD_HOUR_FIGURES).', SUM(accounts) AS accounts, SUM(CASE WHEN signup_day < ? THEN accounts ELSE 0 END) AS matured, SUM(CASE WHEN signup_day < ? THEN activated ELSE 0 END) AS activated',
            [$day, $day],
        );
        $open = $this->assignmentFigures(
            GameAssignment::query()->whereIn('game_assignments.period_id', $periodIds)->where('game_assignments.assigned_at', '>=', $through->addHour()),
            $maturedBefore,
        );
        $parts = $hours->unionAll($accounts)->unionAll($open);

        if ($changed === []) {
            return $parts;
        }

        // Every hour changed is one counted, before the hours since: no assignment is read twice.
        return $parts->unionAll($this->assignmentFigures(
            GameAssignment::query()
                ->whereIn('game_assignments.period_id', $periodIds)
                ->where(function (Builder $hours) use ($changed): void {
                    foreach ($changed as $hour) {
                        $hours->orWhere(fn (Builder $within): Builder => $within->where('game_assignments.assigned_at', '>=', $hour)->where('game_assignments.assigned_at', '<', $hour->addHour()));
                    }
                }),
            $maturedBefore,
        ));
    }

    /**
     * The assignments given with their attempts, each attempt's confirmed
     * account's attribution (credited_accounts) — of two credited to it, the
     * lower id's, the account withConfirmedAccounts() takes — and its email.
     * An attempt is one row: it has one such account at most, and one email
     * (its unique attempt_id). Each attempt's account is looked up by the
     * attempt (account_attributions_attempt_index) rather than every
     * confirmed account grouped, so reading a few hours costs what they hold.
     *
     * @param  Builder<GameAssignment>  $assignments
     * @return Builder<GameAssignment>
     */
    private function assignmentRows(Builder $assignments): Builder
    {
        return $assignments
            ->leftJoin('game_attempts', 'game_attempts.assignment_id', '=', 'game_assignments.id')
            ->leftJoin('account_attributions as credited_accounts', fn (JoinClause $join): JoinClause => $join
                ->on('credited_accounts.credited_attempt_id', '=', 'game_attempts.id')
                ->whereNotNull('credited_accounts.confirmed_at')
                ->whereNotExists(fn ($lower) => $lower
                    ->from('account_attributions as lower_accounts')
                    ->whereColumn('lower_accounts.credited_attempt_id', 'credited_accounts.credited_attempt_id')
                    ->whereNotNull('lower_accounts.confirmed_at')
                    ->whereColumn('lower_accounts.user_id', '<', 'credited_accounts.user_id')))
            ->leftJoin('game_email_captures', 'game_email_captures.attempt_id', '=', 'game_attempts.id');
    }

    /**
     * The funnel of the assignments given per period and version, in
     * PERIOD_FIGURES' order: each assignment once for every step any attempt
     * of it reached, every attempt, and — with a cut — the confirmed accounts,
     * the matured and the activated; without one, PERIOD_HOUR_FIGURES alone.
     *
     * @param  Builder<GameAssignment>  $assignments
     * @return Builder<GameAssignment>
     */
    private function assignmentFigures(Builder $assignments, ?CarbonImmutable $maturedBefore): Builder
    {
        return $this->assignmentRows($assignments)
            ->groupBy('game_assignments.period_id', 'game_assignments.version_id')
            ->select('game_assignments.period_id', 'game_assignments.version_id')
            ->selectRaw(
                'COUNT(DISTINCT game_assignments.id) AS assigned,
                COUNT(DISTINCT CASE WHEN game_attempts.id IS NOT NULL THEN game_assignments.id END) AS started,
                COUNT(DISTINCT CASE WHEN game_attempts.status = ? THEN game_assignments.id END) AS completed,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM game_events WHERE game_events.attempt_id = game_attempts.id AND game_events.type = ?) THEN game_assignments.id END) AS result_viewed,
                COUNT(DISTINCT CASE WHEN game_email_captures.id IS NOT NULL THEN game_assignments.id END) AS emailed,
                COUNT(DISTINCT CASE WHEN game_attempts.goal_reached_at IS NOT NULL THEN game_assignments.id END) AS goal,
                COUNT(game_attempts.id) AS attempts,
                SUM(CASE WHEN game_attempts.status = ? THEN 1 ELSE 0 END) AS attempts_completed',
                [GameAttemptStatus::Completed->value, GameEventType::ResultViewed->value, GameAttemptStatus::Completed->value],
            )
            ->when($maturedBefore !== null, fn (Builder $query): Builder => $query->selectRaw(
                'COUNT(DISTINCT credited_accounts.user_id) AS accounts,
                COUNT(DISTINCT CASE WHEN credited_accounts.signed_up_at < ? THEN credited_accounts.user_id END) AS matured,
                COUNT(DISTINCT CASE WHEN credited_accounts.signed_up_at < ? AND credited_accounts.activated_at IS NOT NULL THEN credited_accounts.user_id END) AS activated',
                [$maturedBefore, $maturedBefore],
            ));
    }

    /**
     * Per game, over a window: the attempts started and completed, the
     * anonymous visitors, and the new accounts the attempts led to — the
     * library's columns. Games with nothing in the window are absent.
     *
     * @param  list<int>  $gameIds
     * @return array<int, array{started: int, completed: int, visitors: int, registered: int, goal_reached: int}>
     */
    public function library(array $gameIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($gameIds === []) {
            return [];
        }

        $attempts = $this->withConfirmedAccounts(GameAttempt::query())
            ->whereIn('game_attempts.game_id', $gameIds)
            ->where('game_attempts.started_at', '>=', $from)
            ->where('game_attempts.started_at', '<', $to)
            ->groupBy('game_attempts.game_id')
            ->select('game_attempts.game_id')
            ->selectRaw(
                'COUNT(*) AS started,
                SUM(CASE WHEN game_attempts.status = ? THEN 1 ELSE 0 END) AS completed,
                COUNT(DISTINCT confirmed_accounts.user_id) AS registered,
                SUM(CASE WHEN game_attempts.goal_reached_at IS NOT NULL THEN 1 ELSE 0 END) AS goal_reached',
                [GameAttemptStatus::Completed->value],
            )
            ->toBase()
            ->get()
            ->keyBy('game_id');
        $visitors = GameEvent::query()
            ->whereIn('game_events.game_id', $gameIds)
            ->where('game_events.type', GameEventType::View->value)
            ->where('game_events.audience', GameAudience::Anonymous->value)
            ->where('game_events.occurred_at', '>=', $from)
            ->where('game_events.occurred_at', '<', $to)
            ->groupBy('game_events.game_id')
            ->select('game_events.game_id')
            ->selectRaw('COUNT(DISTINCT game_events.visitor_hash) AS visitors', [])
            ->toBase()
            ->get()
            ->keyBy('game_id');

        $library = [];

        foreach ($gameIds as $gameId) {
            $row = $attempts->get($gameId);
            $seen = $visitors->get($gameId);

            if ($row === null && $seen === null) {
                continue;
            }

            $library[$gameId] = [
                'started' => (int) ($row->started ?? 0),
                'completed' => (int) ($row->completed ?? 0),
                'visitors' => (int) ($seen->visitors ?? 0),
                'registered' => (int) ($row->registered ?? 0),
                'goal_reached' => (int) ($row->goal_reached ?? 0),
            ];
        }

        return $library;
    }

    /**
     * The people of the scope who began signing up from a game, by how:
     * `email`, a provider, or the site's `register` or `login` dialog — the
     * detail a registration_cta_clicked event carries. A person who tried two
     * ways counts under each.
     *
     * @return array<string, int>
     */
    public function signUpMethods(GameMetricsScope $scope): array
    {
        $person = self::person($scope);
        $rows = $this->attemptEvents($scope)
            ->where('game_events.type', GameEventType::RegistrationCtaClicked->value)
            ->whereNotNull('game_events.provider')
            ->groupBy('game_events.provider')
            ->select('game_events.provider')
            ->selectRaw("COUNT(DISTINCT {$person}) AS people", [])
            ->orderBy('game_events.provider')
            ->toBase()
            ->get();
        $methods = [];

        foreach ($rows as $row) {
            $methods[(string) $row->provider] = (int) $row->people;
        }

        return $methods;
    }

    /**
     * A version's Duel step by step, from its attempts' events: the people
     * the result was shown to, who took the challenge (the attempt entering
     * the Duel), fought each rival by its place on the ladder, met the gate,
     * went on past it with Not now, beat the boss and clicked the save block,
     * by screen; the fights lost and the rematches played; and the accounts
     * signed up after a play took the challenge, and confirmed.
     *
     * @return array{result: int, accepted: int, fought: array<int, int>, gate: int, dismissed: int, losses: int, rematches: int, champions: int, saves: array<string, int>, confirmed: int}
     */
    public function ladder(GameMetricsScope $scope, int $versionId): array
    {
        $person = self::person($scope);
        $rows = $this->attemptEvents($scope)
            ->where('game_attempts.version_id', $versionId)
            ->where(fn (Builder $events) => $events
                ->whereIn('game_events.type', array_map(fn (GameEventType $type): string => $type->value, [
                    GameEventType::ResultViewed, GameEventType::DuelStarted, GameEventType::DuelFinished, GameEventType::GateViewed,
                    GameEventType::GateDismissed, GameEventType::LadderCompleted, GameEventType::SavePromptClicked,
                ]))
                ->orWhere(fn (Builder $entered) => $entered->where('game_events.type', GameEventType::StepViewed->value)->where('game_events.step_type', GameFlowStepType::Duel->value)))
            ->groupBy('game_events.type', 'game_events.round_index', 'game_events.provider')
            ->select('game_events.type', 'game_events.round_index', 'game_events.provider')
            ->selectRaw("COUNT(DISTINCT {$person}) AS people, COUNT(*) AS times", [])
            ->toBase()
            ->get();
        $ladder = ['result' => 0, 'accepted' => 0, 'fought' => [], 'gate' => 0, 'dismissed' => 0, 'losses' => 0, 'rematches' => 0, 'champions' => 0, 'saves' => [], 'confirmed' => 0];

        // Each step's people from its one row; losses and rematches are fights, summed over the ladder's places.
        foreach ($rows as $row) {
            $people = (int) $row->people;
            $type = GameEventType::from((string) $row->type);

            match (true) {
                $type === GameEventType::ResultViewed => $ladder['result'] = $people,
                $type === GameEventType::StepViewed => $ladder['accepted'] = $people,
                $type === GameEventType::DuelStarted && $row->provider === 'rematch' => $ladder['rematches'] += (int) $row->times,
                $type === GameEventType::DuelStarted && $row->round_index !== null => $ladder['fought'][(int) $row->round_index] = $people,
                $type === GameEventType::DuelFinished && $row->provider === 'lost' => $ladder['losses'] += (int) $row->times,
                $type === GameEventType::GateViewed => $ladder['gate'] = $people,
                $type === GameEventType::GateDismissed => $ladder['dismissed'] = $people,
                $type === GameEventType::LadderCompleted => $ladder['champions'] = $people,
                $type === GameEventType::SavePromptClicked => $ladder['saves'][(string) $row->provider] = $people,
                default => null,
            };
        }

        ksort($ladder['fought']);
        // An account the Duel can claim: signed up once its play had entered the Duel, and confirmed.
        $ladder['confirmed'] = AccountAttribution::query()
            ->whereNotNull('account_attributions.confirmed_at')
            ->whereIn('account_attributions.credited_attempt_id', $this->attempts($scope)->where('game_attempts.version_id', $versionId)->select('game_attempts.id'))
            ->whereExists(GameEvent::query()
                ->whereColumn('game_events.attempt_id', 'account_attributions.credited_attempt_id')
                ->where('game_events.type', GameEventType::StepViewed->value)
                ->where('game_events.step_type', GameFlowStepType::Duel->value)
                ->whereColumn('game_events.occurred_at', '<=', 'account_attributions.signed_up_at'))
            ->distinct()
            ->count('account_attributions.user_id');

        return $ladder;
    }

    /** The column a person of the scope's audience is told apart by: an anonymous visitor's cookie hash, a player's account. */
    private static function person(GameMetricsScope $scope): string
    {
        return $scope->audience === GameAudience::Anonymous ? 'game_attempts.visitor_hash' : 'game_attempts.user_id';
    }

    /** The same, on a `view` event. */
    private static function viewer(GameMetricsScope $scope): string
    {
        return $scope->audience === GameAudience::Anonymous ? 'game_events.visitor_hash' : 'game_events.user_id';
    }

    /**
     * The visitors of `view` events — already split, or not — each person
     * once: the events grouped by person first, then the people of each group
     * counted. The same number a distinct count of the people gives, read by
     * grouping rather than by sorting every event. The scope's views are of
     * its one audience, so a person is that audience's viewer column; a view
     * without one is nobody.
     *
     * @param  Builder<GameEvent>  $views
     * @return Builder<GameEvent>
     */
    private function visitorCounts(Builder $views, GameMetricsScope $scope, bool $split): Builder
    {
        $viewer = self::viewer($scope);
        $people = $views->addSelect("{$viewer} as person")->groupBy($viewer);

        return GameEvent::query()
            ->fromSub($people->toBase(), 'people')
            ->when($split, fn (Builder $query) => $query->groupBy('people.bucket')->select('people.bucket'))
            ->selectRaw('COUNT(people.person) AS visitors', []);
    }

    /**
     * The attempts' figures — already split, or not — in one read: each
     * person's attempts summed up first, then the people of each group
     * counted and their sums added. A starter is a person with an attempt, a
     * finisher one with a completed attempt, a person who reached the goal
     * one with an attempt that did — as a distinct count of the person
     * counts them, attempts nobody can be told apart by (no person) left
     * out. Played again counts the people with more than one attempt, and
     * the attempts with no person as one more when there are several of
     * them, since grouping by person puts them together. Accounts are summed
     * rather than counted distinct: an attempt has one confirmed account at
     * most and an account is credited to one attempt
     * (account_attributions_user_unique), so no account is in two people's
     * sums.
     *
     * @param  Builder<GameAttempt>  $attempts  with their confirmed accounts (withConfirmedAccounts())
     * @return Builder<GameAttempt>
     */
    private function attemptCounts(Builder $attempts, GameMetricsScope $scope, bool $split): Builder
    {
        $person = self::person($scope);
        $people = $attempts
            ->addSelect("{$person} as person")
            ->groupBy($person)
            ->selectRaw(
                'COUNT(*) AS attempts,
                SUM(CASE WHEN game_attempts.status = ? THEN 1 ELSE 0 END) AS completed,
                MAX(CASE WHEN game_attempts.status = ? THEN 1 ELSE 0 END) AS finished,
                COUNT(confirmed_accounts.user_id) AS registered,
                SUM(CASE WHEN game_attempts.goal_reached_at IS NOT NULL THEN 1 ELSE 0 END) AS goal_reached,
                MAX(CASE WHEN game_attempts.goal_reached_at IS NOT NULL THEN 1 ELSE 0 END) AS reached_goal',
                [GameAttemptStatus::Completed->value, GameAttemptStatus::Completed->value],
            );

        return GameAttempt::query()
            ->fromSub($people->toBase(), 'people')
            ->when($split, fn (Builder $query) => $query->groupBy('people.bucket')->select('people.bucket'))
            ->selectRaw(
                'SUM(people.attempts) AS started,
                SUM(people.completed) AS completed,
                COUNT(people.person) AS starters,
                SUM(CASE WHEN people.person IS NOT NULL THEN people.finished ELSE 0 END) AS finishers,
                SUM(people.registered) AS registered,
                SUM(people.goal_reached) AS goal_reached,
                SUM(CASE WHEN people.person IS NOT NULL THEN people.reached_goal ELSE 0 END) AS goal_people,
                SUM(CASE WHEN people.attempts > ? THEN 1 ELSE 0 END) AS replayers',
                [1],
            );
    }

    /** @return Builder<GameEvent> the scope's `view` events, of the people with a visit the filter admits when it narrows */
    private function viewEvents(GameMetricsScope $scope): Builder
    {
        return GameEvent::query()
            ->where('game_events.game_id', $scope->gameId)
            ->where('game_events.type', GameEventType::View->value)
            ->where('game_events.audience', $scope->audience->value)
            ->where('game_events.occurred_at', '>=', $scope->from)
            ->where('game_events.occurred_at', '<', $scope->to)
            ->when($scope->versionId !== null, fn (Builder $query) => $query->where('game_events.version_id', $scope->versionId))
            ->when($scope->visits->narrows(), fn (Builder $query) => $query->whereIn(
                self::viewer($scope),
                TrafficVisit::query()->fromSub($this->people($scope, false), 'visit_people')->select('visit_people.person'),
            ));
    }

    /**
     * The people of the scope's audience with a recorded visit of the game
     * the filter admits — a guest by the browser's hash; a player by an
     * account a browser of such a visit signed up or in on, or by the visit
     * a play of theirs came on — as `person`, with the visit's device and
     * country when asked for: a person who came from two places is there
     * once for each.
     *
     * @return Builder<TrafficVisit>
     */
    private function people(GameMetricsScope $scope, bool $withPlace): Builder
    {
        // Analytics' own rows of the visits once filled and up to date: the same visits, narrower to read.
        $table = $this->gate->reads() ? 'analytics_visits' : 'traffic_visits';
        $place = $withPlace ? [$table.'.'.TrafficDimension::Device->columns()[0], $table.'.'.TrafficDimension::Country->columns()[0]] : [];
        // Visits of the window only: one that ran into it from before counts, one long over does not —
        // and none runs on past the longest attribution window, so older arrivals are never read.
        $visits = fn (): Builder => ($this->gate->reads() ? AnalyticsVisit::query() : TrafficVisit::query())->tracked()->matching($scope->visits)
            ->where($table.'.arrived_at', '>=', self::earliestArrival($scope))
            ->where($table.'.arrived_at', '<', $scope->to)
            ->where($table.'.last_seen_at', '>=', $scope->from);

        if ($scope->audience === GameAudience::Anonymous) {
            // A guest by a visit of this game, or by the visit a play of theirs came on — a paid click
            // landing on another game holds the browser, and the play is counted by it.
            $plays = $visits()
                ->join('game_attempts', 'game_attempts.traffic_visit_id', '=', $table.'.id')
                ->where('game_attempts.game_id', $scope->gameId)
                ->select([$table.'.visitor_hash as person', ...$place]);

            return $visits()
                ->where($table.'.game_id', $scope->gameId)
                ->select([$table.'.visitor_hash as person', ...$place])
                ->union($plays);
        }

        $browsers = $visits()
            ->join('account_browsers', 'account_browsers.visitor_hash', '=', $table.'.visitor_hash')
            ->where($table.'.game_id', $scope->gameId)
            ->select(['account_browsers.user_id as person', ...$place]);

        return $visits()
            ->join('game_attempts', 'game_attempts.traffic_visit_id', '=', $table.'.id')
            ->where('game_attempts.game_id', $scope->gameId)
            ->whereNotNull('game_attempts.user_id')
            ->select(['game_attempts.user_id as person', ...$place])
            ->union($browsers);
    }

    /**
     * The earliest a visit of the scope can have arrived: a visit is seen —
     * a play, a step — only while it holds its browser, never longer than the
     * longest attribution window a source can have, so a day more than that
     * before the window is as far back as a visit that ran into it began.
     * A click id that came back later is counted from the window it began in.
     */
    private static function earliestArrival(GameMetricsScope $scope): CarbonImmutable
    {
        return $scope->from->subDays(max(PresetSchema::ATTRIBUTION_DAYS) + 1);
    }

    /** @return Builder<GameAttempt> the attempts started in the scope */
    private function attempts(GameMetricsScope $scope): Builder
    {
        return $this->cohort(GameAttempt::query(), $scope);
    }

    /**
     * Attempts with the confirmed account credited to each, if any
     * (`confirmed_accounts.user_id`): an account counts for the game once it
     * is confirmed, on the play it was credited to when it signed up — on any
     * page of the site, in any session. At most one row per attempt, so the
     * attempts' own counts stay as they are.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query  of attempts, or of a table `game_attempts` is joined to
     * @return Builder<TModel>
     */
    private function withConfirmedAccounts(Builder $query): Builder
    {
        $confirmed = AccountAttribution::query()
            ->whereNotNull('confirmed_at')
            ->whereNotNull('credited_attempt_id')
            ->groupBy('credited_attempt_id')
            ->select('credited_attempt_id')
            ->selectRaw('MIN(user_id) AS user_id', []);

        return $query->leftJoinSub($confirmed, 'confirmed_accounts', 'confirmed_accounts.credited_attempt_id', '=', 'game_attempts.id');
    }

    /**
     * The scope's attempts a way on sent to a post, each with what led from
     * there to an account: its `post_sign_in_form` (sign_in_forms), the
     * recorded visit it came on (form_visits), and the accounts credited to
     * it that signed up on a post (post_sign_ups) — an attempt once for each
     * such account, so only distinct people are counted from it.
     *
     * @return Builder<GameAttempt>
     */
    private function postSignIns(GameMetricsScope $scope): Builder
    {
        return $this->attempts($scope)
            ->where('game_attempts.onward_kind', GameOnwardKind::Post->value)
            ->leftJoin('game_events as sign_in_forms', fn (JoinClause $join): JoinClause => $join
                ->on('sign_in_forms.attempt_id', '=', 'game_attempts.id')
                ->where('sign_in_forms.type', '=', GameEventType::PostSignInForm->value))
            ->leftJoin('traffic_visits as form_visits', 'form_visits.id', '=', 'game_attempts.traffic_visit_id')
            ->leftJoin('account_attributions as post_sign_ups', fn (JoinClause $join): JoinClause => $join
                ->on('post_sign_ups.credited_attempt_id', '=', 'game_attempts.id')
                ->where('post_sign_ups.signup_place', '=', AccountSignupPlace::Post->value));
    }

    /**
     * The condition, as SQL with its binding, that keeps the recorded visit's
     * `signup_form_at` standing in for the sign-in form only on plays sent on
     * before the game's first `post_sign_in_form`: that mark is set by a
     * sign-up dialog opened anywhere — the feed, another page — not on the
     * post alone, so once the game records the form itself, only the event
     * counts. No condition while the game has recorded none: every play is
     * from before. The game's first such event is one bound read, made once
     * per game for every funnel this instance reads — a page's, which reads
     * the window, the window before and the splits.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function beforeFirstSignInForm(int $gameId): array
    {
        if (! array_key_exists($gameId, $this->firstSignInForms)) {
            $first = GameEvent::query()->where('game_id', $gameId)->where('type', GameEventType::PostSignInForm->value)->min('occurred_at');
            $this->firstSignInForms[$gameId] = $first === null ? null : CarbonImmutable::parse((string) $first);
        }

        $first = $this->firstSignInForms[$gameId];

        return $first === null ? ['', []] : [' AND game_attempts.onward_at < ?', [$first]];
    }

    /**
     * A moment some minutes after a column's, as SQL with its bindings: the
     * one expression each engine writes its own way.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private static function minutesAfter(string $column, int $minutes): array
    {
        $driver = (new GameAttempt)->getConnection()->getDriverName();

        return match ($driver) {
            'pgsql' => ["({$column} + CAST(? AS interval))", ["{$minutes} minutes"]],
            'mysql', 'mariadb' => ["DATE_ADD({$column}, INTERVAL ? MINUTE)", [$minutes]],
            'sqlite' => ["datetime({$column}, ?)", ["+{$minutes} minutes"]],
            default => throw new LogicException("A game's figures cannot add minutes to a moment on the {$driver} driver."),
        };
    }

    /**
     * The events of the attempts started in the scope. Every event of an
     * attempt is recorded on the attempt's own game at the moment it happens
     * (GameEventRecorder, called with the attempt's game by every action that
     * records one), so never before the attempt started: the event's game and
     * the window's start keep every event the join keeps, and let the read
     * range over the game's events from the window on (game_id, type,
     * occurred_at) rather than over every event of the types ever recorded.
     * Nothing bounds it above — an attempt's events go on after the window.
     *
     * @return Builder<GameEvent>
     */
    private function attemptEvents(GameMetricsScope $scope): Builder
    {
        return $this->cohortJoin(GameEvent::query(), 'game_events.attempt_id', $scope)
            ->where('game_events.game_id', $scope->gameId)
            ->where('game_events.occurred_at', '>=', $scope->from);
    }

    /**
     * Rows of another table that belong to an attempt started in the scope.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function cohortJoin(Builder $query, string $attemptColumn, GameMetricsScope $scope): Builder
    {
        return $this->cohort($query->join('game_attempts', 'game_attempts.id', '=', $attemptColumn), $scope);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function cohort(Builder $query, GameMetricsScope $scope): Builder
    {
        return $query
            ->where('game_attempts.game_id', $scope->gameId)
            ->where('game_attempts.audience', $scope->audience->value)
            ->where('game_attempts.started_at', '>=', $scope->from)
            ->where('game_attempts.started_at', '<', $scope->to)
            ->when($scope->versionId !== null, fn (Builder $inner) => $inner->where('game_attempts.version_id', $scope->versionId))
            // Of a play's own visit, whichever game it landed on: one that arrived before the play, within the longest attribution window.
            ->when($scope->visits->narrows(), fn (Builder $inner) => $inner->whereIn(
                'game_attempts.traffic_visit_id',
                ($this->gate->reads() ? AnalyticsVisit::query() : TrafficVisit::query())->tracked()->matching($scope->visits)
                    ->where('arrived_at', '>=', self::earliestArrival($scope))
                    ->where('arrived_at', '<', $scope->to)
                    ->select('id'),
            ));
    }

    /**
     * The query split by version, flow or content set, read from the version
     * each row belongs to; or by the device, country or country group of the
     * recorded visits behind it — a play's own visit, a visitor's visits of
     * the game; unsplit without a group.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<list<string>>  $countryGroups
     * @return Builder<TModel>
     */
    private function grouped(Builder $query, string $versionColumn, ?string $by, GameMetricsScope $scope, array $countryGroups, bool $views): Builder
    {
        if ($by === null) {
            return $query;
        }

        if (array_key_exists($by, self::GROUPS)) {
            $column = self::GROUPS[$by];

            return $query->join('game_versions', 'game_versions.id', '=', $versionColumn)
                ->addSelect("{$column} as bucket")
                ->groupBy($column);
        }

        $views
            ? $query->joinSub($this->people($scope, true), 'visit_people', 'visit_people.person', '=', self::viewer($scope))
            : $query->join(($this->gate->reads() ? 'analytics_visits' : 'traffic_visits').' as play_visits', 'play_visits.id', '=', 'game_attempts.traffic_visit_id');
        $column = ($views ? 'visit_people.' : 'play_visits.').self::VISIT_GROUPS[$by]->columns()[0];

        if ($by !== 'group') {
            return $query->addSelect("{$column} as bucket")->groupBy($column);
        }

        [$group, $bindings] = self::countryGroup($column, $countryGroups);

        return $query->selectRaw("{$group} AS bucket", $bindings)->groupBy('bucket');
    }

    /**
     * The index of the group a country is in, as SQL: the groups of the price
     * set but the last in turn, then the last for every other country and an
     * unknown one. A group naming no country takes none.
     *
     * @param  list<list<string>>  $groups
     * @return array{0: string, 1: list<mixed>}
     */
    private static function countryGroup(string $column, array $groups): array
    {
        $cases = [];
        $bindings = [];

        foreach ($groups as $index => $countries) {
            if ($countries !== []) {
                $cases[] = "WHEN {$column} IN (".implode(', ', array_fill(0, count($countries), '?')).') THEN ?';
                array_push($bindings, ...$countries);
                $bindings[] = $index;
            }
        }

        // A CASE needs one WHEN at least: an unknown country is in the last group as well.
        if ($cases === []) {
            $cases[] = "WHEN {$column} IS NULL THEN ?";
            $bindings[] = count($groups);
        }

        return ['CASE '.implode(' ', $cases).' ELSE ? END', [...$bindings, count($groups)]];
    }

    /** A row's bucket as a key: a number for an id or a group's index, the text of a device or country, '' for an unknown country. */
    private static function bucket(mixed $value): int|string
    {
        return is_numeric($value) ? (int) $value : (string) $value;
    }

    /**
     * The rows of a grouped aggregate by bucket (0 unsplit), every figure a
     * whole number.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return array<int|string, array<string, int>>
     */
    private function counts(Builder $query): array
    {
        $counts = [];

        foreach ($query->toBase()->get() as $row) {
            $values = (array) $row;
            $bucket = array_key_exists('bucket', $values) ? self::bucket($values['bucket']) : 0;
            unset($values['bucket']);
            $counts[$bucket] = array_map(fn (mixed $value): int => (int) $value, $values);
        }

        return $counts;
    }
}
