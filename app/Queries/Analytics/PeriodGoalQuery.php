<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\FunnelStepType;
use App\Enums\GameAudience;
use App\Enums\GameEventType;
use App\Models\AnalyticsMoment;
use App\Models\GameAssignment;
use App\Models\GameAttempt;
use App\Models\GameTrafficPeriod;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * How many of the visitors a traffic period gave each version reached a goal
 * of Analytics → Funnels, counted from their start of the game
 * (FunnelDefinition::fromGame()): a visitor counts once, by any play begun
 * on their assignment, a play begun after the period ended among them — as
 * the period's other figures count them (GameMetricsQuery::periodFunnel()) —
 * as long as it was begun within the most days Analytics reads at a time
 * (analytics.max_range_days) from the period's first.
 *
 * Each time somebody reached it counts for one play, the last begun before it
 * (FunnelQuery::finishedLast()), whichever period that was of.
 *
 * A play is known here by the visit it was recorded on and the second it
 * began: the start FunnelQuery counts from is that event of the play. So
 * what one play brought is never another's, though both were on one visit,
 * and one begun on no recorded visit reaches nothing. Of two plays begun on one
 * visit in one second nothing tells which the start was, and each is taken for
 * it. The two are brought
 * together by a union and a grouping rather than a join: how many plays end
 * in the goal no engine can tell beforehand, and a join planned for a few
 * looks them up one at a time. Every value bound.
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
        $finished = $this->funnels->finishedLast($goal, $this->days($period, $goal, $now));

        if ($finished === null) {
            return null;
        }

        $both = self::plays($period)->unionAll(AnalyticsMoment::query()->fromSub($finished, 'f')
            ->select(['f.visit_id', 'f.began_at'])
            ->selectRaw('0 AS version_id, 0 AS assignment_id, 1 AS reached', []));
        $plays = GameAssignment::query()->fromSub($both, 'b')
            ->groupBy('b.visit_id', 'b.began_at')
            ->selectRaw('MAX(b.version_id) AS version_id, MAX(b.assignment_id) AS assignment_id, MAX(b.reached) AS reached', []);

        return GameAssignment::query()->fromSub($plays, 'p')
            ->where('p.reached', 1)
            ->where('p.assignment_id', '>', 0)
            ->groupBy('p.version_id')
            ->select('p.version_id')
            ->selectRaw('COUNT(DISTINCT p.assignment_id) AS visitors', [])
            ->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->version_id => (int) $row->visitors])->all();
    }

    /**
     * Why what the goal counts can't be told of the period: nobody it was
     * given to can do it, it ran for longer than is read at a time, or some
     * of what would be counted is deleted by now — which the versions don't
     * lose alike, as a guest's vote goes sooner than a member's.
     */
    public static function untold(FunnelDefinition $goal, GameTrafficPeriod $period, CarbonImmutable $now): ?string
    {
        $began = $period->started_at->utc();
        $most = (int) config('analytics.max_range_days');
        $ran = (int) $began->startOfDay()->diffInDays(($period->ended_at ?? $now)->utc()->startOfDay(), true) + 1;
        $onPosts = array_find($goal->steps, FunnelQuery::isKeptWithPosts(...));
        $isGone = fn (int $days): bool => $began->lessThan($now->subDays($days));
        [$posts, $plays] = [(int) config('traffic.retention_days.visit_details'), min((int) config('games.retention_days.events'), (int) config('traffic.retention_days.visits'))];

        return match (true) {
            $period->audience === GameAudience::Authenticated && array_any($goal->steps, fn (FunnelStep $step): bool => $step->type === FunnelStepType::SignedUp) => 'It has a sign-up in it, and logged-in players have an account already.',
            $ran > $most => 'This period '.($period->ended_at === null ? 'has been running' : 'ran').' for '.$ran.' days, and a goal is counted over '.$most.' at most.',
            $onPosts !== null && $isGone($posts) => '“'.$onPosts->type->label().'” is kept for '.$posts.' days, and this period began before that.',
            $isGone($plays) => 'The plays of a game are kept for '.$plays.' days, and this period began before that.',
            default => null,
        };
    }

    /**
     * Every play begun on the period's assignments and on a recorded visit,
     * on the days read at most, with the second it began as analytics_moments keeps one: the one
     * expression each engine writes its own way.
     *
     * @return Builder<GameAssignment> visit_id, began_at, version_id, assignment_id, reached
     */
    private static function plays(GameTrafficPeriod $period): Builder
    {
        $driver = (new GameAttempt)->getConnection()->getDriverName();

        return GameAssignment::query()
            ->join('game_attempts', 'game_attempts.assignment_id', '=', 'game_assignments.id')
            ->join('game_events', 'game_events.attempt_id', '=', 'game_attempts.id')
            ->where('game_assignments.period_id', $period->id)
            ->where('game_events.game_id', $period->game_id)
            ->where('game_events.type', GameEventType::Started->value)
            ->where('game_events.occurred_at', '<', self::lastDay($period)->addDay())
            ->whereNotNull('game_attempts.traffic_visit_id')
            ->select('game_attempts.traffic_visit_id as visit_id')
            ->selectRaw(match ($driver) {
                'pgsql' => 'CAST(EXTRACT(EPOCH FROM game_events.occurred_at) AS bigint) AS began_at',
                'mysql', 'mariadb' => "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', game_events.occurred_at) AS began_at",
                'sqlite' => "CAST(strftime('%s', game_events.occurred_at) AS INTEGER) AS began_at",
                default => throw new LogicException("A period's plays can't be told by the second on the {$driver} driver."),
            }, [])
            ->addSelect(['game_assignments.version_id', 'game_assignments.id as assignment_id'])
            ->selectRaw('0 AS reached', []);
    }

    /**
     * The days the plays of the period's assignments were begun on, and one
     * more on each side: a paid visit's day is its network's, which can be
     * the one before or after. And as many after them as the goal gives: a
     * later play begun by then, of whichever period, takes what the last of
     * these would have brought. Whose a play is, its assignment says.
     */
    private function days(GameTrafficPeriod $period, FunnelDefinition $goal, CarbonImmutable $now): AnalyticsPeriod
    {
        $from = $period->started_at->utc()->startOfDay();
        $last = GameAttempt::query()
            ->join('game_assignments', 'game_assignments.id', '=', 'game_attempts.assignment_id')
            ->where('game_assignments.period_id', $period->id)
            ->max('game_attempts.started_at');
        $to = CarbonImmutable::parse($last ?? $from, 'UTC')->startOfDay()->min(self::lastDay($period));

        return AnalyticsPeriod::ofDays($from->subDay()->toDateString(), $to->addDays(1 + (int) $goal->window->days())->min($now->utc()->startOfDay()->addDay())->toDateString(), $now);
    }

    /** The last day whose plays are counted: as many days from the period's first as are read at a time. */
    private static function lastDay(GameTrafficPeriod $period): CarbonImmutable
    {
        return $period->started_at->utc()->startOfDay()->addDays((int) config('analytics.max_range_days') - 1);
    }
}
