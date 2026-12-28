<?php

namespace App\Actions\Analytics;

use App\Enums\AnalyticsStep;
use App\Models\AnalyticsDirtyDay;
use App\Models\AnalyticsRollupState;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Analytics\AnalyticsRollupQuery;
use App\Queries\Analytics\AnalyticsVisitsQuery;
use App\Support\Analytics\AnalyticsRollupWindow;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * Keeps the rows Growth → Analytics reads (analytics_visits) up to date with
 * the visits, for analytics:refresh-visits (docs/architecture/analytics.md,
 * "What a tab reads"), in this order while the time given lasts:
 *
 *  1. the days whose visits still change by themselves (AnalyticsRollupWindow):
 *     today's UTC day and later every time, the earlier ones every fifth
 *     minute — then the rows count as brought up to date. Analytics keeps
 *     what a tab read for ten minutes anyway, and a day read costs seconds;
 *  2. the older days marked as changed (MarkAnalyticsDayAction), the earliest
 *     first, each unmarked once read unless it changed again meanwhile — then
 *     marked as of now, since what is left is the change made during the read;
 *  3. until every day has been, the days not filled yet, the earliest first,
 *     from the first visit's — and once they reach the days of 1, and every
 *     day of 1 this run skipped has been read too, the rows count as filled,
 *     and Analytics reads them;
 *  4. where the cells of each day's people are kept (analytics_cells), until
 *     every day has them, the days without, the earliest first, from the
 *     first visit's to the last day of 1 — then the cells count as filled,
 *     and Analytics reads them; each day's cells are written again with its
 *     rows from then on (RefreshAnalyticsDayAction). Each day written carries
 *     the registration steps a funnel reads (analytics_funnel_cells); once
 *     the cells are filled, until every day has the steps — the days written
 *     before them have none — every day's cells are written again, the
 *     earliest first, and then the registration funnel reads them; and so
 *     again from the first day whenever a run of a release that writes no
 *     steps (a code-only rollback) brought the rows up to date since the
 *     last run here;
 *  5. likewise the sums of each day's games' visits (analytics_game_days),
 *     on every engine, until every day has them — then they count as filled,
 *     and a game's figures read them;
 *  6. the moments of each step (analytics_moments) of every day read above,
 *     after its rows and never in their way — a failure is reported, and the
 *     days are filled again from the one it was of — and, until every day
 *     has them, the days without, the earliest first; every day again
 *     whenever a run of a release that writes none (a code-only rollback)
 *     brought the rows up to date since the last run here, as it took the
 *     marks of the days that changed with it;
 *  7. when asked, the days given back from today again, their cells, sums
 *     and moments too, a check that nothing was missed.
 */
final class RefreshAnalyticsVisitsAction
{
    private const int DIRTY_DAYS = 50;

    public function __construct(
        private readonly RefreshAnalyticsDayAction $day,
        private readonly RefreshAnalyticsCellsAction $cells,
        private readonly RefreshAnalyticsGameDaysAction $gameDays,
        private readonly RefreshAnalyticsMomentsAction $moments,
        private readonly NumberMembersAction $numbers,
        private readonly AnalyticsRollupQuery $rollup,
        private readonly AnalyticsVisitsQuery $visits,
        private readonly AnalyticsRollupGate $gate,
    ) {}

    /**
     * @param  float  $deadline  the moment to stop by (microtime)
     * @param  int  $recheckDays  how many days back from today to read again, after the rest; none when 0
     * @return array{days: int, written: int, filled: bool}
     */
    public function handle(float $deadline, int $recheckDays = 0, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $window = AnalyticsRollupWindow::days($now);
        $today = $now->toDateString();
        $due = $recheckDays > 0 || $now->minute % AnalyticsRollupWindow::WHOLE_MINUTES === 0
            ? $window
            : array_values(array_filter($window, fn (string $day): bool => $day >= $today));
        $days = 0;
        $written = 0;

        foreach ($due as $day) {
            $written += $this->day->handle($day);
            $days++;
        }

        $state = AnalyticsRollupState::current();
        // A run of a release that writes no registration steps — a code-only rollback — brought the rows up to date
        // after the last run that does, and may have written days' cells without them: every day is written again
        // before the funnel reads them. Each run here stamps both moments as one, so the next run finds them equal.
        $stepsLeftBehind = $state->funnel_refreshed_at === null
            || ($state->refreshed_at !== null && $state->funnel_refreshed_at->lessThan($state->refreshed_at));
        $momentsLeftBehind = $state->moments_refreshed_at !== null && $state->refreshed_at !== null
            && $state->moments_refreshed_at->lessThan($state->refreshed_at);
        // Nor does a run of a release that knows fewer steps, or this one's first, have the days' others.
        $momentsAgain = $momentsLeftBehind || $state->moments_of !== AnalyticsStep::known();

        if ($momentsLeftBehind) {
            $this->numbers->forgetNumbersOfDeleted();
        }

        $state->forceFill([
            'refreshed_at' => $now,
            'funnel_refreshed_at' => $now,
            ...($stepsLeftBehind ? ['funnel_cells_through' => null, 'funnel_cells_filled_at' => null] : []),
            'moments_refreshed_at' => $now,
            'moments_of' => AnalyticsStep::known(),
            ...($momentsAgain ? ['moments_through' => null, 'moments_filled_at' => null] : []),
        ])->save();

        $this->keepMoments($state, $due[0], function () use ($due): void {
            array_map($this->moments->ofVisits(...), $due);
            array_map($this->moments->ofPlaysGoneOnWith(...), $due);
            array_map($this->moments->ofMembers(...), $due);
        });

        foreach ($this->rollup->dirtyDays(self::DIRTY_DAYS) as $day => $token) {
            if (microtime(true) >= $deadline) {
                break;
            }

            // A mark can be a deletion, which leaves no row changed: the day's cells and sums are written again whatever.
            $written += $this->day->handle($day, cells: true);
            $this->keepMoments($state, $day, fn (): int => $this->moments->handle($day));
            $days++;

            if (AnalyticsDirtyDay::query()->where('day', $day)->where('token', $token)->delete() === 0) {
                AnalyticsDirtyDay::query()->where('day', $day)->update(['marked_at' => $now]);
            }
        }

        if ($state->filled_at === null) {
            $day = $state->filled_through === null ? $this->visits->firstDay() : CarbonImmutable::parse($state->filled_through, 'UTC')->addDay()->toDateString();

            for (; $day !== null && $day < $window[0]; $day = CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString()) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $written += $this->day->handle($day);
                $days++;
                $state->forceFill(['filled_through' => $day])->save();
            }

            if ($day === null || $day >= $window[0]) {
                // The days of 1 this run left for the fifth minute, before
                // Analytics starts reading the rows: otherwise the first
                // minutes would show those days as they were filled, not as
                // they are. A deadline reached first leaves the rows unfilled,
                // for the next run.
                $complete = true;

                foreach (array_diff($window, $due) as $skipped) {
                    if (microtime(true) >= $deadline) {
                        $complete = false;

                        break;
                    }

                    $written += $this->day->handle($skipped);
                    $days++;
                }

                if ($complete) {
                    $state->forceFill(['filled_at' => $now])->save();
                }
            }
        }

        if ($state->filled_at !== null && $state->cells_filled_at === null && $this->gate->cellsKept()) {
            $last = $window[count($window) - 1];
            $day = $state->cells_through === null ? $this->visits->firstDay() : CarbonImmutable::parse($state->cells_through, 'UTC')->addDay()->toDateString();
            // Every day this fill writes carries the registration steps: while they are as far as the cells, they go on with them.
            $withSteps = $state->funnel_cells_filled_at === null && $state->funnel_cells_through === $state->cells_through;

            for (; $day !== null && $day <= $last; $day = CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString()) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $this->cells->handle($day);
                $state->forceFill(['cells_through' => $day, ...($withSteps ? ['funnel_cells_through' => $day] : [])])->save();
            }

            if ($day === null || $day > $last) {
                $state->forceFill(['cells_filled_at' => $now, ...($withSteps ? ['funnel_cells_filled_at' => $now] : [])])->save();
            }
        }

        if ($state->cells_filled_at !== null && $state->funnel_cells_filled_at === null && $this->gate->cellsKept()) {
            $last = $window[count($window) - 1];
            $day = $state->funnel_cells_through === null ? $this->visits->firstDay() : CarbonImmutable::parse($state->funnel_cells_through, 'UTC')->addDay()->toDateString();

            for (; $day !== null && $day <= $last; $day = CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString()) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $this->cells->handle($day);
                $state->forceFill(['funnel_cells_through' => $day])->save();
            }

            if ($day === null || $day > $last) {
                $state->forceFill(['funnel_cells_filled_at' => $now])->save();
            }
        }

        if ($state->filled_at !== null && $state->game_days_filled_at === null) {
            $last = $window[count($window) - 1];
            $day = $state->game_days_through === null ? $this->visits->firstDay() : CarbonImmutable::parse($state->game_days_through, 'UTC')->addDay()->toDateString();

            for (; $day !== null && $day <= $last; $day = CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString()) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $this->gameDays->handle($day);
                $state->forceFill(['game_days_through' => $day])->save();
            }

            if ($day === null || $day > $last) {
                $state->forceFill(['game_days_filled_at' => $now])->save();
            }
        }

        if ($state->moments_filled_at === null) {
            $last = $window[count($window) - 1];
            $day = $state->moments_through === null ? $this->visits->firstDay() : CarbonImmutable::parse($state->moments_through, 'UTC')->addDay()->toDateString();

            for (; $day !== null && $day <= $last; $day = CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString()) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                // The members of the day before: their steps go on the sessions of visits of either day.
                $kept = $this->keepMoments($state, $day, function () use ($day): void {
                    $this->moments->ofVisits($day);
                    $this->moments->ofPlaysGoneOnWith($day);
                    $this->moments->ofMembers(CarbonImmutable::parse($day, 'UTC')->subDay()->toDateString());
                });

                if (! $kept) {
                    break;
                }

                $state->forceFill(['moments_through' => $day])->save();
            }

            if ($day === null || $day > $last) {
                $state->forceFill(['moments_filled_at' => $now])->save();
            }
        }

        for ($back = $recheckDays; $back > 0 && microtime(true) < $deadline; $back--) {
            $day = $now->subDays($back)->toDateString();

            if ($day < $window[0]) {
                $written += $this->day->handle($day, cells: true);
                $this->keepMoments($state, $day, fn (): int => $this->moments->handle($day));
                $days++;
            }
        }

        return ['days' => $days, 'written' => $written, 'filled' => $state->filled_at !== null];
    }

    /**
     * Writes moments, the earliest of them of the day given. A failure is
     * reported rather than thrown — nothing that reads the rows waits on the
     * moments — and leaves the days from that one to be filled again.
     *
     * @param  Closure(): mixed  $write
     * @return bool whether it ran through
     */
    private function keepMoments(AnalyticsRollupState $state, string $day, Closure $write): bool
    {
        try {
            $write();

            return true;
        } catch (Throwable $failure) {
            report($failure);
            $before = CarbonImmutable::parse($day, 'UTC')->subDay()->toDateString();
            $state->forceFill([
                // Every day has them once filled; until then, those up to the day the fill had come to.
                'moments_through' => $state->moments_filled_at !== null ? $before : ($state->moments_through === null ? null : min($state->moments_through, $before)),
                'moments_filled_at' => null,
            ])->save();

            return false;
        }
    }
}
