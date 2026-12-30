<?php

namespace App\Actions\Games;

use App\Actions\Traffic\Concerns\LooksThroughNewSteps;
use App\Enums\FunnelWindow;
use App\Enums\GameEventType;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameVersion;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\FunnelQuery;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Games\Play\GameVisitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Marks the plays that reached the goal of their flow, where that is one of
 * Analytics → Funnels (ListedGoal). For analytics:refresh-visits, right after
 * it wrote the moments (analytics_moments): of whoever took a step since the
 * last time (LooksThroughNewSteps), each time the goal was reached counts for
 * one play of the game, the last begun of those it can have followed —
 * whichever version that was, so versions with other goals take none of each
 * other's. It is marked as every goal of a flow is, once an attempt and from
 * the moment it is found (GameMilestoneRecorder::markGoal()): analytics,
 * comparison and the Goal postback follow. A version is asked as it was
 * published, whatever became of the goal since; nothing is read while none
 * has a goal of the list, and none is found while funnels are switched off.
 */
final class MarkFlowGoalsReachedAction
{
    use LooksThroughNewSteps;

    /** How long ago a step may have been taken for its goal to be looked for the first time, or after a pause. */
    private const int LOOKS_BACK_DAYS = 7;

    public function __construct(
        private readonly AnalyticsRollupGate $gate,
        private readonly FunnelQuery $funnels,
        private readonly GameMilestoneRecorder $milestones,
    ) {}

    /** How many plays were marked, until so late (microtime()). */
    public function handle(float $deadline): int
    {
        if (! $this->gate->readsMoments()) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $wanted = $this->wanted($now);
        $since = $wanted === [] ? null : max(min(array_column($wanted, 'since')), $now->subDays(self::LOOKS_BACK_DAYS));
        $marked = 0;

        $this->lookThrough('flow_goals_marked_to', 'flow_goals_mark_tries', $since, $deadline, function (array $people) use ($wanted, $now, &$marked): ?array {
            $failed = [];

            foreach ($wanted as ['goal' => $goal, 'versions' => $versions]) {
                try {
                    $starts = $this->starts($goal, $people, $now);

                    if ($starts === null) {
                        return null;
                    }

                    $marked += $this->mark($goal, $versions, $starts);
                } catch (Throwable $failure) {
                    $failed[$goal->id] = $failure;
                }
            }

            return $failed;
        });

        return $marked;
    }

    /**
     * What is asked: each goal a version was published with, as it counted
     * then, with the versions that ask the same of the same game. None of a
     * version so long out of traffic that no play of it has time left.
     *
     * @return list<array{goal: ListedGoal, versions: non-empty-list<int>, since: CarbonImmutable}>
     */
    private function wanted(CarbonImmutable $now): array
    {
        if (! config('analytics.funnels.enabled')) {
            return [];
        }

        $wanted = [];
        $over = $now->subDays((int) FunnelWindow::Quarter->days() + self::LOOKS_BACK_DAYS);

        foreach (GameVersion::query()->whereNotNull('goal_id')
            ->where(fn ($query) => $query->whereNull('retired_at')->orWhere('retired_at', '>=', $over))
            ->orderBy('id')->get() as $version) {
            $goal = $version->flowGoal();

            if (! $goal instanceof ListedGoal || $goal->asks === null) {
                continue;
            }

            $same = array_find_key($wanted, fn (array $asked): bool => $asked['goal']->is($goal));

            if ($same === null) {
                $wanted[] = ['goal' => $goal, 'versions' => [(int) $version->id], 'since' => $version->published_at->toImmutable()];
            } else {
                $wanted[$same]['versions'][] = (int) $version->id;
            }
        }

        return $wanted;
    }

    /**
     * When the plays began that these people reached the goal from, by the
     * visit each was on: of those one time can have followed, the last.
     *
     * @param  non-empty-list<int>  $people
     * @return array<int, array<int, true>>|null by visit, the seconds; null until the moments can be read
     */
    private function starts(ListedGoal $goal, array $people, CarbonImmutable $now): ?array
    {
        $days = min(($goal->asks?->window->days() ?? 0) + self::LOOKS_BACK_DAYS + 1, (int) config('analytics.max_range_days') - 2);
        $finished = $goal->asks === null ? null : $this->funnels->finished(
            $goal->asks,
            AnalyticsPeriod::ofDays($now->utc()->subDays($days)->toDateString(), $now->utc()->addDay()->toDateString(), $now),
            array_map(fn (int $person): array => [$person, $person], $people),
        );

        if ($finished === null) {
            return null;
        }

        $last = [];

        foreach ($finished->toBase()->get() as $row) {
            $time = $row->person_key.'.'.$row->done_at;
            $known = $last[$time] ?? null;

            if ($known === null || [(int) $row->began_at, (int) $row->id] > [$known['at'], $known['id']]) {
                $last[$time] = ['at' => (int) $row->began_at, 'id' => (int) $row->id, 'visit' => (int) $row->visit_id];
            }
        }

        $starts = [];

        foreach ($last as $start) {
            $starts[$start['visit']][$start['at']] = true;
        }

        return $starts;
    }

    /**
     * Marks the attempts of these versions begun then. A play is known here by
     * its visit and the second it began: the start the goal is counted from is
     * that event of the attempt. Of two begun in one second the later is it.
     *
     * @param  non-empty-list<int>  $versions
     * @param  array<int, array<int, true>>  $starts
     */
    private function mark(ListedGoal $goal, array $versions, array $starts): int
    {
        if ($starts === []) {
            return 0;
        }

        $attempts = GameAttempt::query()->whereIn('traffic_visit_id', array_keys($starts))->whereIn('version_id', $versions)->whereNull('goal_reached_at')
            ->orderByDesc('id')->pluck('traffic_visit_id', 'id');
        $began = GameEvent::query()->whereIn('attempt_id', $attempts->keys())->where('type', GameEventType::Started)->get(['attempt_id', 'occurred_at'])->keyBy('attempt_id');
        $marked = 0;

        foreach ($attempts as $attemptId => $visitId) {
            $at = $began->get($attemptId)?->occurred_at->getTimestamp();

            if ($at === null || ! isset($starts[(int) $visitId][$at])) {
                continue;
            }

            unset($starts[(int) $visitId][$at]);
            $marked += DB::transaction(function () use ($attemptId, $goal): int {
                $attempt = GameAttempt::query()->whereKey($attemptId)->whereNull('goal_reached_at')->lockForUpdate()->first();

                if ($attempt === null) {
                    return 0;
                }

                $this->milestones->markGoal($attempt, new GameVisitor($attempt->audience, $attempt->user_id, $attempt->visitor_hash), $goal);

                return 1;
            });
        }

        return $marked;
    }
}
