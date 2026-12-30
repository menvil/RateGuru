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
 * other's; what counted for one play counts for no other, though two people
 * turned out to be one since. It is marked as every goal of a flow is, once an
 * attempt (GameMilestoneRecorder::markGoal()): analytics and comparison count
 * it from the moment it is found, the click and its Goal postback from when it
 * was reached. A version is asked as it was published, whatever became of the
 * goal since; nothing is read while none has a goal of the list, and none is
 * found while funnels are switched off.
 */
final class MarkFlowGoalsReachedAction
{
    use LooksThroughNewSteps;

    /** How long after it was reached a goal is still found: it is a minute as a rule, and longer the first time or after a pause. */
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
                    $times = $this->times($goal, $people, $now);

                    if ($times === null) {
                        return null;
                    }

                    $marked += $this->mark($goal, $versions, $times, $now->subDays(self::LOOKS_BACK_DAYS));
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
     * version so long out of traffic that no play of it has time left, or of
     * one whose snapshot can't be read.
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
            ->select(['id', 'game_id', 'goal', 'goal_id', 'snapshot', 'published_at'])->lazyById(20) as $version) {
            try {
                $goal = $version->flowGoal();
            } catch (Throwable $unreadable) {
                report($unreadable);

                continue;
            }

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
     * Each time these people reached the goal, by the second they did, with the
     * starts it can have followed — by the visit and the second of each, the
     * last first.
     *
     * @param  non-empty-list<int>  $people
     * @return array<int, non-empty-array<int, non-empty-list<array{visit: int, at: int}>>>|null by person; null until the moments can be read
     */
    private function times(ListedGoal $goal, array $people, CarbonImmutable $now): ?array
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

        $times = [];

        foreach ($finished->orderBy('done_at')->orderByDesc('began_at')->orderByDesc('r.id')->toBase()->get() as $row) {
            $times[(int) $row->person_key][(int) $row->done_at][] = ['visit' => (int) $row->visit_id, 'at' => (int) $row->began_at];
        }

        return $times;
    }

    /**
     * Marks the attempts of these versions the goal was reached from, each time
     * from the last begun of the starts it can have followed. Not what counted
     * for a play already, nor — where one thing done can be of two times
     * (FunnelQuery::canShare()) — a time with anything of one that counts:
     * three votes are not the last two of them and one more. Nor one reached
     * longer ago than a goal is found.
     *
     * @param  non-empty-list<int>  $versions
     * @param  array<int, non-empty-array<int, non-empty-list<array{visit: int, at: int}>>>  $times
     */
    private function mark(ListedGoal $goal, array $versions, array $times, CarbonImmutable $since): int
    {
        $plays = $this->plays($goal, $times);
        $shares = $goal->asks !== null && FunnelQuery::canShare($goal->asks);
        $marked = 0;

        foreach ($times as $ofPerson) {
            $counted = $taken = [];

            foreach (array_merge(...$ofPerson) as $start) {
                $play = $plays[$start['visit']][$start['at']] ?? null;
                $done = $play?->goal_done_at?->getTimestamp();

                if ($play !== null && $done !== null) {
                    $counted[$done] = true;
                    $taken = in_array($play->version_id, $versions, true) ? [...$taken, [$start['at'], $done]] : $taken;
                }
            }

            foreach ($ofPerson as $done => [$start]) {
                if (isset($counted[$done]) || ($shares && array_any($taken, fn (array $time): bool => $start['at'] < $time[1] && $time[0] < $done))) {
                    continue;
                }

                $play = $plays[$start['visit']][$start['at']] ?? null;

                // A play of a version with another goal takes nothing from the next.
                if ($play === null || ! in_array($play->version_id, $versions, true)) {
                    continue;
                }

                $taken[] = [$start['at'], $done];

                if ($play->goal_reached_at === null && $done >= $since->getTimestamp()) {
                    $marked += $this->markPlay((int) $play->id, $goal, CarbonImmutable::createFromTimestamp($done, 'UTC'));
                }
            }
        }

        return $marked;
    }

    /**
     * The plays of the goal's game begun then. A play is known here by its
     * visit and the second it began: the start the goal is counted from is
     * that event of the attempt. Of two begun in one second the later is it.
     *
     * @param  array<int, non-empty-array<int, non-empty-list<array{visit: int, at: int}>>>  $times
     * @return array<int, array<int, GameAttempt>> by visit and second
     */
    private function plays(ListedGoal $goal, array $times): array
    {
        $visits = array_values(array_unique(array_column(array_merge([], ...array_map(fn (array $ofPerson): array => array_merge(...$ofPerson), array_values($times))), 'visit')));

        if ($visits === []) {
            return [];
        }

        $attempts = GameAttempt::query()->whereIn('traffic_visit_id', $visits)->where('game_id', $goal->gameId())
            ->orderByDesc('id')->get(['id', 'version_id', 'traffic_visit_id', 'goal_reached_at', 'goal_done_at']);
        $began = GameEvent::query()->whereIn('attempt_id', $attempts->modelKeys())->where('type', GameEventType::Started)->get(['attempt_id', 'occurred_at'])->keyBy('attempt_id');
        $plays = [];

        foreach ($attempts as $attempt) {
            $at = $began->get($attempt->id)?->occurred_at->getTimestamp();

            if ($at !== null) {
                $plays[(int) $attempt->traffic_visit_id][$at] ??= $attempt;
            }
        }

        return $plays;
    }

    private function markPlay(int $attemptId, ListedGoal $goal, CarbonImmutable $doneAt): int
    {
        return DB::transaction(function () use ($attemptId, $goal, $doneAt): int {
            $attempt = GameAttempt::query()->whereKey($attemptId)->whereNull('goal_reached_at')->lockForUpdate()->first();

            if ($attempt === null) {
                return 0;
            }

            $this->milestones->markGoal($attempt, new GameVisitor($attempt->audience, $attempt->user_id, $attempt->visitor_hash), $goal, $doneAt);

            return 1;
        });
    }
}
