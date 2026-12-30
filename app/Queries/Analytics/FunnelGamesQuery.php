<?php

namespace App\Queries\Analytics;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\AnalyticsStep;
use App\Enums\FunnelStepType;
use App\Models\AnalyticsMoment;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\PlaysInside;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * A step of a funnel that starts a game, unfolded (Growth → Analytics →
 * Funnels → Unfold the game): how far its people got in the version each
 * started there — the very moments of the step (FunnelQuery::arrivals()), and
 * what the same person did in the same version from there to the end of the
 * funnel's time.
 *
 * Whoever started several versions there counts in the one they got furthest
 * in, the first of as far: everyone is in one, and all of them together are
 * the people of the step. So of a step narrowed to a version, in order, a
 * round has as many people as a funnel with it for its next step; of any
 * version it can have fewer, a person counting in one of them alone, and of a
 * funnel in any order too, which takes a round from before the start as well.
 * Reads only; every value bound.
 */
final class FunnelGamesQuery implements RawSqlPersistenceBoundary
{
    /** How far the result is: past every round there can be. */
    private const int RESULT = 1_000_000;

    /** Later than anything: all the time a visit's session has. */
    private const int ALWAYS = 2_147_483_647;

    public function __construct(private readonly FunnelQuery $funnels) {}

    /**
     * Null until the moments can be read.
     *
     * @param  int  $step  from 1: one that starts a game (canUnfold())
     */
    public function inside(FunnelDefinition $funnel, AnalyticsPeriod $period, int $step): ?PlaysInside
    {
        if (! self::canUnfold($funnel, $step)) {
            throw new InvalidArgumentException('Only a step that starts a game can be unfolded.');
        }

        $arrivals = $this->funnels->arrivals($funnel, $period, $step);

        if ($arrivals === null) {
            return null;
        }

        $rows = AnalyticsMoment::query()->fromSub(self::byPerson($this->plays($arrivals, $funnel, $period, $step)), 'c')->where('c.best', 1)
            ->groupBy('c.subject', 'c.version_id', 'c.furthest')
            ->select('c.subject', 'c.version_id', 'c.furthest')
            ->selectRaw('COUNT(*) AS people', [])
            ->toBase()->get();
        $versions = [];

        foreach ($rows as $row) {
            $version = (int) $row->version_id;
            $versions[$version] ??= ['game' => (int) $row->subject, 'version' => $version, 'marks' => [], 'result' => 0];

            if ((int) $row->furthest === self::RESULT) {
                $versions[$version]['result'] = (int) $row->people;
            } else {
                $versions[$version]['marks'][(int) $row->furthest] = (int) $row->people;
            }
        }

        return PlaysInside::of(array_values($versions));
    }

    /**
     * The moments of the games the step can be, each with until when what it
     * is counts: of a start that is the step's, to the end of its time; of a
     * round or a result, of the last such start before it in that version, or
     * 0 where there is none. The starts are found, and carried to what came
     * after, by sorting both together once: how many people got there no
     * planner can tell, and it would look each of them up on its own.
     *
     * @param  Builder<AnalyticsMoment>  $arrivals
     * @return Builder<AnalyticsMoment> person_key, subject, version_id, t, starts, mark, until_at
     */
    private function plays(Builder $arrivals, FunnelDefinition $funnel, AnalyticsPeriod $period, int $step): Builder
    {
        $of = $funnel->steps[$step - 1];
        $inVisit = $funnel->window->days() === null;
        $session = $inVisit ? ['session_id'] : [];
        $games = AnalyticsMoment::query()->from('analytics_moments as m')
            ->whereIn('m.step', [AnalyticsStep::GameStarted->value, AnalyticsStep::RoundAnswered->value, AnalyticsStep::ResultSeen->value])
            ->whereBetween('m.day', FunnelQuery::reach($funnel, $period))
            ->whereNotNull('m.version_id')
            ->when($of->numberOf('game') !== null, fn (Builder $those): Builder => $those->where('m.subject', $of->numberOf('game')))
            ->when($of->numberOf('version') !== null, fn (Builder $those): Builder => $those->where('m.version_id', $of->numberOf('version')))
            ->when($inVisit, fn (Builder $those): Builder => $those->whereNotNull('m.session_id'))
            ->select(['m.person_key', ...array_map(fn (string $column): string => 'm.'.$column, $session), 'm.subject', 'm.version_id', 'm.happened_at as t'])
            ->selectRaw('CASE WHEN m.step = ? THEN 1 ELSE 0 END AS starts, CASE m.step WHEN ? THEN CAST(m.detail AS integer) WHEN ? THEN ? ELSE 0 END AS mark, 0 AS until_at', [AnalyticsStep::GameStarted->value, AnalyticsStep::RoundAnswered->value, AnalyticsStep::ResultSeen->value, self::RESULT]);
        $got = AnalyticsMoment::query()->fromSub($arrivals, 'a')
            ->select(['a.person_key', ...array_map(fn (string $column): string => 'a.'.$column, $session)])
            ->selectRaw('0 AS subject, 0 AS version_id, a.got_at AS t, 0 AS starts, 0 AS mark, '.($inVisit ? '? AS until_at' : 'a.until_at'), $inVisit ? [self::ALWAYS] : []);
        $person = implode(', ', array_map(fn (string $column): string => 'q.'.$column, ['person_key', ...$session]));
        $started = AnalyticsMoment::query()->fromSub($games->unionAll($got), 'q')->select('q.*')
            ->selectRaw("CASE WHEN q.starts = 1 THEN MAX(q.until_at) OVER (PARTITION BY {$person}, q.t) ELSE 0 END AS own_until", []);

        return AnalyticsMoment::query()->fromSub($started, 'q')->where('q.subject', '>', 0)
            ->select('q.person_key', 'q.subject', 'q.version_id', 'q.t', 'q.starts', 'q.mark')
            ->selectRaw("CASE WHEN q.starts = 1 THEN q.own_until ELSE MAX(q.own_until) OVER (PARTITION BY {$person}, q.subject, q.version_id ORDER BY q.t RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) END AS until_at", []);
    }

    /**
     * Each person with each version they started at the step: how far they
     * got in it in time, and whether it is the one they count in (best).
     *
     * @param  Builder<AnalyticsMoment>  $plays
     * @return Builder<AnalyticsMoment> subject, version_id, furthest, best
     */
    private static function byPerson(Builder $plays): Builder
    {
        $versions = AnalyticsMoment::query()->fromSub($plays, 'p')->where('p.until_at', '>', 0)
            ->groupBy('p.person_key', 'p.subject', 'p.version_id')
            ->select('p.person_key', 'p.subject', 'p.version_id')
            ->selectRaw('MAX(CASE WHEN p.t <= p.until_at THEN p.mark ELSE 0 END) AS furthest, MIN(p.t) AS began', []);

        return AnalyticsMoment::query()->fromSub($versions, 'r')->select('r.subject', 'r.version_id', 'r.furthest')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY r.person_key ORDER BY r.furthest DESC, r.began, r.version_id) AS best', []);
    }

    /** Whether a step starts a game, so there is a way through one to look at. */
    public static function canUnfold(FunnelDefinition $funnel, int $step): bool
    {
        return ($funnel->steps[$step - 1] ?? null)?->type === FunnelStepType::GameStarted;
    }
}
