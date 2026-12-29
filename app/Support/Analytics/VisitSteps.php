<?php

namespace App\Support\Analytics;

use App\Enums\AnalyticsStep;
use App\Enums\GameEventType;
use App\Enums\TrafficChannel;
use App\Support\Traffic\Capture\BotSignals;

/**
 * The steps a visit recorded, each with the second it happened
 * (AnalyticsStep::ofVisits()), read from its row of traffic_visits, its rows
 * of traffic_visit_posts and the events of the plays begun on it: that it
 * came — once its page ran, as every visitor of Analytics is counted —, the
 * registration steps, each day the visitor of a paid click came back while it
 * held their browser, each post it opened or shared, each vote or rating
 * answer a guest cast that waits for an account, each game it saw and what
 * was done in each play. None of a crawler's visit.
 *
 * Whether each was done in the visit's own session, too. A visit the site
 * records itself takes nothing once its session is over but a sign-in, which
 * goes on a visit up to a day old, and what is done in a play gone on with
 * later: of those, what came after a silence longer than a session lasts, and
 * everything after it, was done on a later visit. A paid click keeps all its
 * browser does for days, with no other visit recorded meanwhile. Pure.
 */
final class VisitSteps
{
    /** @var list<string> the columns of traffic_visits a visit's steps, person and session are read from */
    public const array COLUMNS = [
        'id', 'visitor_hash', 'network_day', 'arrived_at', 'last_seen_at', 'holds_until', 'entry_visit_id', 'opened_at', 'bot_flags',
        'channel', 'origin', 'landing_key', 'game_id', 'version_id',
        'auth_opened_at', 'auth_trigger', 'register_form_at', 'social_started_at', 'signup_submitted_at', 'signup_refused_at', 'login_at',
    ];

    /** @var list<string> the columns of traffic_visit_stays */
    public const array STAY_COLUMNS = ['visit_id', 'began_at', 'last_at'];

    /** @var list<string> the columns of traffic_visit_posts */
    public const array POST_COLUMNS = ['visit_id', 'post_id', 'views', 'first_at', 'shared_at', 'waiting_vote_at', 'waiting_rating_at'];

    /** @var array<string, AnalyticsStep> what an event of a play is a step of, by its type */
    private const array PLAYS = [
        GameEventType::Started->value => AnalyticsStep::GameStarted,
        GameEventType::RoundAnswered->value => AnalyticsStep::RoundAnswered,
        GameEventType::Completed->value => AnalyticsStep::GameFinished,
        GameEventType::ResultViewed->value => AnalyticsStep::ResultSeen,
        GameEventType::StepViewed->value => AnalyticsStep::FlowStepSeen,
        GameEventType::EmailCaptured->value => AnalyticsStep::GameEmailLeft,
        GameEventType::GoalReached->value => AnalyticsStep::GameGoalReached,
        GameEventType::ShareClicked->value => AnalyticsStep::ResultShared,
        GameEventType::Replay->value => AnalyticsStep::GameReplayed,
        GameEventType::Exit->value => AnalyticsStep::GameLeft,
        GameEventType::DuelStarted->value => AnalyticsStep::DuelStarted,
        GameEventType::DuelFinished->value => AnalyticsStep::DuelFinished,
        GameEventType::LadderCompleted->value => AnalyticsStep::LadderFinished,
    ];

    /** @var list<string> the events after which a play has a result, whether it was looked at or not */
    private const array RESULTS = [
        GameEventType::Completed->value,
        GameEventType::ResultViewed->value,
        GameEventType::DuelFinished->value,
        GameEventType::LadderCompleted->value,
    ];

    /** @var array<string, AnalyticsStep> the steps kept as a moment of the visit itself, by their column */
    private const array MOMENTS = [
        'auth_opened_at' => AnalyticsStep::AuthOpened,
        'register_form_at' => AnalyticsStep::RegisterForm,
        'social_started_at' => AnalyticsStep::SocialStarted,
        'signup_submitted_at' => AnalyticsStep::SignupSubmitted,
        'signup_refused_at' => AnalyticsStep::SignupRefused,
        'login_at' => AnalyticsStep::LoggedIn,
    ];

    /**
     * The last second a visit says whose it is by: of all it recorded but
     * what was done in its plays after its own session, by whoever then was
     * at the browser.
     *
     * @param  list<array{step: AnalyticsStep, at: int, own: bool, ...}>  $steps
     */
    public static function lastOf(array $steps): ?int
    {
        $own = array_filter($steps, fn (array $step): bool => $step['own'] || ! self::isOfPlays($step['step']));

        return $own === [] ? null : max(array_column($own, 'at'));
    }

    /** Whether a step can be of a play, which goes on after the visit it began on. */
    public static function isOfPlays(AnalyticsStep $step): bool
    {
        return in_array($step, [AnalyticsStep::GameSeen, AnalyticsStep::GameQuit], true) || in_array($step, self::PLAYS, true);
    }

    /** @return list<string> the types of the events of a play that are steps (GameEventType) */
    public static function playEvents(): array
    {
        return array_keys(self::PLAYS);
    }

    /**
     * @param  array<string, mixed>  $visit  COLUMNS
     * @param  iterable<array<string, mixed>>  $posts  its rows, POST_COLUMNS
     * @param  iterable<array<string, mixed>>  $plays  the events of the plays begun on it (AnalyticsMomentsQuery::plays()), the earliest first
     * @param  int  $silence  how long a session lasts with nothing done in it, in seconds
     * @param  list<array{0: int, 1: int}>  $stays  the times its visitor was on the site while it held their browser (stays())
     * @return list<array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null, own: bool, until: int}> the earliest first, each with whether it was in the visit's own session and until when that is known to have gone on by then
     */
    public static function of(array $visit, iterable $posts, iterable $plays, int $silence, array $stays = []): array
    {
        if (BotSignals::isCrawler((int) $visit['bot_flags'])) {
            return [];
        }

        $steps = [];

        if ($visit['opened_at'] !== null) {
            $steps[] = self::step(AnalyticsStep::Arrived, $visit['arrived_at'], detail: self::way($visit));
        }

        foreach (self::MOMENTS as $column => $step) {
            if ($visit[$column] !== null) {
                $steps[] = self::step($step, $visit[$column], detail: $step === AnalyticsStep::AuthOpened ? (string) $visit['auth_trigger'] : '');
            }
        }

        foreach ($posts as $post) {
            $id = (int) $post['post_id'];

            // The row begins again at the first view, so of a post opened its beginning is when it was.
            if ((int) $post['views'] > 0) {
                $steps[] = self::step(AnalyticsStep::PostOpened, $post['first_at'], $id);
            }

            foreach (['shared_at' => AnalyticsStep::PostShared, 'waiting_vote_at' => AnalyticsStep::GuestVoted, 'waiting_rating_at' => AnalyticsStep::GuestRated] as $column => $step) {
                if ($post[$column] !== null) {
                    $steps[] = self::step($step, $post[$column], $id);
                }
            }
        }

        $steps = [...$steps, ...self::ofGames($visit, $plays)];
        $held = $visit['holds_until'] !== null;

        usort($steps, fn (array $one, array $other): int => $one['at'] <=> $other['at']);
        $last = $held ? self::seconds($visit['arrived_at']) : self::seconds($visit['last_seen_at']);

        return array_map(function (array $step) use ($held, $silence, $stays, &$last): array {
            $later = $held || $step['step'] === AnalyticsStep::LoggedIn || self::isOfPlays($step['step']);
            $own = ! $later || $silence >= $step['at'] - $last;
            $last = $own ? self::wentOn(max($last, $step['at']), $stays, $silence) : $last;

            return [...$step, 'own' => $own, 'until' => $last];
        }, $steps);
    }

    /**
     * That the visitor of a paid click came back while it held their browser,
     * once a UTC day after the one it was made on: at the beginning of a stay,
     * or — of the time before those were kept, and of a play gone on with in a
     * tab left open — at whatever else the click recorded; after a silence as
     * long as ends a session, and never before its page first ran. What was
     * done on another visit, and a goal, which an account reaches wherever it
     * is confirmed, say nothing of this browser. What it did besides breaks
     * the silence, and is no return to this click.
     *
     * @param  array<string, mixed>  $visit
     * @param  array<int, array{step: AnalyticsStep, at: int, ...}>  $steps  of()
     * @param  list<array{0: int, 1: int}>  $stays  stays()
     * @param  array<int, mixed>  $elsewhere  by their place, the steps done in a session known, on another visit
     * @param  list<array{0: int, 1: int, ...}>  $others  from when to when the browser was busy with anything but the click
     * @return list<array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null, own: bool, until: int}>
     */
    public static function returns(array $visit, array $steps, array $stays, int $silence, array $elsewhere = [], array $others = []): array
    {
        if ($visit['holds_until'] === null || $visit['opened_at'] === null || BotSignals::isCrawler((int) $visit['bot_flags'])) {
            return [];
        }

        $last = self::seconds($visit['arrived_at']);
        $arrived = gmdate('Y-m-d', $last);
        $until = self::seconds($visit['holds_until']);
        // Everything that shows the visitor was there: from when to when, and whether a return can be by it.
        $signs = [[$opened = self::seconds($visit['opened_at']), $opened, false]];

        foreach ($steps as $n => ['step' => $step, 'at' => $at]) {
            if (! isset($elsewhere[$n]) && $step !== AnalyticsStep::GameGoalReached) {
                $signs[] = [$at, $at, true];
            }
        }

        foreach ($stays as [$began, $still]) {
            $signs[] = [$began, $still, true];
        }

        foreach ($others as [$began, $still]) {
            $signs[] = [$began, $still, false];
        }

        usort($signs, fn (array $one, array $other): int => [$one[0], $one[2]] <=> [$other[0], $other[2]]);
        $came = [];

        foreach ($signs as [$at, $still, $shows]) {
            $day = gmdate('Y-m-d', $at);

            if ($shows && $at >= $opened && $at <= $until && $at - $last > $silence && $day > $arrived) {
                $came[$day] ??= [...self::step(AnalyticsStep::CameBack, gmdate('Y-m-d H:i:s', $at)), 'own' => false, 'until' => $at];
            }

            $last = max($last, $still);
        }

        return array_values($came);
    }

    /**
     * The times a visitor was on the site while a paid click held their
     * browser, as traffic_visit_stays keeps them.
     *
     * @param  iterable<array<string, mixed>>  $rows  STAY_COLUMNS, the earliest first
     * @return list<array{0: int, 1: int}> from when to when
     */
    public static function stays(iterable $rows): array
    {
        $stays = [];

        foreach ($rows as $row) {
            $stays[] = [self::seconds($row['began_at']), self::seconds($row['last_at'])];
        }

        return $stays;
    }

    /**
     * Until when a session something was last done in at the moment given is
     * known to have gone on, by the stays recorded meanwhile.
     *
     * @param  list<array{0: int, 1: int}>  $stays  stays()
     */
    public static function wentOn(int $last, array $stays, int $silence): int
    {
        foreach ($stays as [$began, $still]) {
            $last = $silence >= $began - $last ? max($last, $still) : $last;
        }

        return $last;
    }

    /**
     * The games the visit saw — a visit is of one game, seen as it came,
     * unless it came to another page and that says of no game but by a play —
     * and what was done in its plays.
     *
     * @param  array<string, mixed>  $visit
     * @param  iterable<array<string, mixed>>  $plays
     * @return list<array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null}>
     */
    private static function ofGames(array $visit, iterable $plays): array
    {
        $seen = $steps = $finished = [];
        $entered = $visit['entry_visit_id'] === null || (int) $visit['entry_visit_id'] === (int) $visit['id'];

        // Of a session's later visit the landing is the session's: it was opened by the game's own page.
        if ($visit['game_id'] !== null && $visit['opened_at'] !== null && (! $entered || LandingRoute::opensGame((string) $visit['landing_key']))) {
            $seen[(int) $visit['game_id']] = self::step(AnalyticsStep::GameSeen, $visit['arrived_at'], (int) $visit['game_id'], version: $visit['version_id'] === null ? null : (int) $visit['version_id']);
        }

        foreach ($plays as $play) {
            $game = (int) $play['game_id'];
            $version = (int) $play['version_id'];
            $type = (string) $play['type'];
            $by = $play['user_id'] === null ? null : (int) $play['user_id'];
            $seen[$game] ??= self::step(AnalyticsStep::GameSeen, $play['occurred_at'], $game, version: $version, by: $by);

            if (in_array($type, self::RESULTS, true)) {
                $finished[(int) $play['attempt_id']] = true;
            }

            // Left with no result yet, which every page of a play offers, is not what was done after one.
            $step = $type === GameEventType::Exit->value && ! isset($finished[(int) $play['attempt_id']]) ? AnalyticsStep::GameQuit : self::PLAYS[$type];
            $steps[] = self::step($step, $play['occurred_at'], $game, match (GameEventType::from($type)) {
                GameEventType::RoundAnswered => (string) ((int) $play['round_index'] + 1),
                // Before the step's key was recorded, its type, which tells it where the flow has one of the type.
                GameEventType::ResultViewed, GameEventType::StepViewed => (string) ($play['step_key'] ?? 'type:'.$play['step_type']),
                GameEventType::GoalReached, GameEventType::Exit => (string) $play['step_type'],
                GameEventType::ShareClicked => (string) $play['provider'],
                GameEventType::DuelStarted => (string) $play['round_index'],
                GameEventType::DuelFinished => $play['round_index'].':'.$play['provider'],
                default => '',
            }, $version, $by);
        }

        return [...array_values($seen), ...$steps];
    }

    /**
     * How a visit came, when it is a step to say so: from a notification, of
     * which kind, or in the installed app.
     *
     * @param  array<string, mixed>  $visit
     */
    private static function way(array $visit): string
    {
        return match (TrafficChannel::tryFrom((string) $visit['channel'])) {
            TrafficChannel::Push => mb_substr('push:'.$visit['origin'], 0, 40),
            TrafficChannel::App => 'app',
            default => '',
        };
    }

    /** A moment as the database hands one back, in UTC, as seconds since 1970. */
    public static function seconds(mixed $moment): int
    {
        return (int) strtotime(substr(str_replace('T', ' ', (string) $moment), 0, 19).' UTC');
    }

    /** @return array{step: AnalyticsStep, at: int, subject: int, detail: string, version: int|null, by: int|null} by: the account that did it in a play, signed in */
    private static function step(AnalyticsStep $step, mixed $at, int $subject = 0, string $detail = '', ?int $version = null, ?int $by = null): array
    {
        return ['step' => $step, 'at' => self::seconds($at), 'subject' => $subject, 'detail' => $detail, 'version' => $version, 'by' => $by];
    }
}
