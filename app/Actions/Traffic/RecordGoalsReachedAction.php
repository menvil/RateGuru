<?php

namespace App\Actions\Traffic;

use App\Actions\Analytics\MarkAnalyticsDayAction;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\AnalyticsMoment;
use App\Models\AnalyticsRollupState;
use App\Models\TrafficPriceSet;
use App\Models\TrafficVisit;
use App\Models\TrafficVisitGoal;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Traffic\PricedGoalsQuery;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Services\Traffic\TrafficVisitWorth;
use App\Support\Analytics\Funnels\FunnelDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records the goals with a price each visit brought (TrafficVisitGoal), for
 * the visits whose own set of prices counts by goals, and brings what such a
 * visit is worth up to date with it. For analytics:refresh-visits, right
 * after it wrote the moments (analytics_moments): whoever took a step since
 * the last time is looked at again, a few hundred people at a time, and what
 * they reached is credited as the chances are counted (TrafficGoalSampleQuery).
 * A goal is recorded of a visit once, and stays though a visit since would be
 * credited instead. How far it got is kept, so a pass cut short goes on from
 * there; and one a goal couldn't be asked in is made again, the other goals
 * recorded all the same, until it was tried for half an hour: then it goes on
 * without. Nothing is read while no visit counts by goals.
 */
final class RecordGoalsReachedAction
{
    /** How many of the moments written since are looked through at a time. */
    private const int MOMENTS = 5000;

    /** How many passes in a row the same moments are looked through while a goal fails: one a minute. */
    public const int TRIES = 30;

    /** How many people a goal is asked of at a time. */
    private const int PEOPLE = 200;

    public function __construct(
        private readonly AnalyticsRollupGate $gate,
        private readonly PricedGoalsQuery $goals,
        private readonly TrafficGoalSampleQuery $sample,
        private readonly TrafficVisitWorth $worth,
        private readonly MarkAnalyticsDayAction $analytics,
    ) {}

    /** How many goals were recorded, until so late (microtime()). */
    public function handle(float $deadline): int
    {
        if (! $this->gate->readsMoments()) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $sets = $this->goals->countingSets($now);
        $wanted = $this->wanted($sets);
        $state = AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID);
        $kept = $state->first(['goals_recorded_to', 'goals_record_tries']);
        $after = $kept?->goals_recorded_to;

        if ($wanted === []) {
            // Begun anew once visits count by goals again: what was done in between isn't theirs.
            $after === null ?: $state->update(['goals_recorded_to' => null, 'goals_record_tries' => 0]);

            return 0;
        }

        if ($after === null) {
            $after = self::before($sets[0]->created_at);
            $state->update(['goals_recorded_to' => $after]);
        }

        $tries = $kept->goals_record_tries ?? 0;
        $recorded = 0;

        do {
            $moments = AnalyticsMoment::query()->where('id', '>', $after)->orderBy('id')->limit(self::MOMENTS)->toBase()->get(['id', 'person_key']);

            if ($moments->isEmpty()) {
                break;
            }

            $failed = [];

            foreach ($moments->pluck('person_key')->map(fn (mixed $person): int => (int) $person)->unique()->values()->chunk(self::PEOPLE) as $people) {
                foreach ($wanted as $goalId => ['goal' => $goal, 'sets' => $of]) {
                    try {
                        $brought = $this->sample->broughtBy($goalId, $goal, array_values($people->all()), $now);

                        if ($brought === null) {
                            // The steps stopped being read meanwhile: from here on again once they are.
                            return $recorded;
                        }

                        $recorded += $this->record($goalId, $of, $brought, $now);
                    } catch (Throwable $failure) {
                        $failed[$goalId] ??= $failure;
                    }
                }
            }

            array_map(report(...), $failed);

            if ($failed !== [] && ++$tries < self::TRIES) {
                $state->update(['goals_record_tries' => $tries]);

                break;
            }

            $tries = 0;
            $after = (int) $moments->last()->id;
            $state->update(['goals_recorded_to' => $after, 'goals_record_tries' => 0]);
        } while ($moments->count() === self::MOMENTS && microtime(true) < $deadline);

        return $recorded;
    }

    /**
     * Every goal one of the sets gives a price, but the three the visit's own
     * marks tell.
     *
     * @param  list<TrafficPriceSet>  $sets
     * @return array<int, array{goal: FunnelDefinition, sets: list<int>}> by goal, with the sets that give it one
     */
    private function wanted(array $sets): array
    {
        $wanted = [];

        foreach ($sets as $set) {
            foreach ($this->goals->in($set) as $priced) {
                if ($priced->isMarkedOnVisit()) {
                    continue;
                }

                try {
                    $wanted[$priced->goal->id] ??= ['goal' => $priced->goal->counts(), 'sets' => []];
                    $wanted[$priced->goal->id]['sets'][] = $set->id;
                } catch (InvalidFunnelException) {
                    // Nobody reaches a goal that can't be counted; Value says so of it.
                }
            }
        }

        return $wanted;
    }

    /**
     * The earliest of what is counted first: each one written moves on how far
     * its person was counted (TrafficGoalSampleQuery), so where writing one
     * fails, what comes after it isn't written either, and all of it is found
     * again.
     *
     * @param  list<int>  $sets
     * @param  array<int, array{first: int, last: int}>  $brought  when each visit first did, and the last time that counts for it
     */
    private function record(int $goalId, array $sets, array $brought, CarbonImmutable $now): int
    {
        if ($brought === []) {
            return 0;
        }

        $visits = TrafficVisit::query()->whereIn('id', array_keys($brought))->whereIn('price_set_id', $sets)->orderBy('id')->pluck('id')
            ->sortBy(fn (int $visitId): int => $brought[$visitId]['last']);
        $had = TrafficVisitGoal::query()->where('goal_id', $goalId)->whereIn('visit_id', $visits)->get()->keyBy('visit_id');
        $recorded = 0;

        foreach ($visits as $visitId) {
            $goal = $had->get($visitId);

            if ($goal !== null) {
                if ($brought[$visitId]['last'] > $goal->counted_to->getTimestamp()) {
                    $goal->update(['counted_to' => self::at($brought[$visitId]['last'])]);
                }

                continue;
            }

            DB::transaction(function () use ($visitId, $goalId, $brought, $now, &$recorded): void {
                $visit = TrafficVisit::query()->whereKey($visitId)->lockForUpdate()->first();

                if ($visit === null) {
                    return;
                }

                TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $goalId, 'reached_at' => self::at($brought[$visit->id]['first']), 'counted_to' => self::at($brought[$visit->id]['last'])]);
                $values = $this->worth->values($visit, $now);
                $visit->forceFill(['value_real' => $values['real'], 'value_expected' => $values['expected']])->save();
                // The visit's day can be long past: Analytics reads it again.
                $this->analytics->handle($visit->network_day, $now);
                $recorded++;
            });
        }

        return $recorded;
    }

    private static function at(int $moment): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($moment, 'UTC');
    }

    /** The last moment before those of a day on — of the day before, too: a network's own day can be behind. */
    private static function before(CarbonImmutable $at): int
    {
        $first = AnalyticsMoment::query()->where('day', '>=', $at->utc()->subDay()->toDateString())->min('id');

        return $first === null ? (int) AnalyticsMoment::query()->max('id') : (int) $first - 1;
    }
}
