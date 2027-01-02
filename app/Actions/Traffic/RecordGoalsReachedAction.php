<?php

namespace App\Actions\Traffic;

use App\Actions\Analytics\MarkAnalyticsDayAction;
use App\Actions\Traffic\Concerns\LooksThroughNewSteps;
use App\Exceptions\Analytics\InvalidFunnelException;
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
 * the visits whose own set of prices gives them one, and brings what such a
 * visit is worth up to date with it. For analytics:refresh-visits, right
 * after it wrote the moments (analytics_moments): of whoever took a step
 * since the last time (LooksThroughNewSteps), what they reached is credited
 * as the chances are counted (TrafficGoalSampleQuery). A goal is recorded of
 * a visit once, and stays though a visit since would be credited instead.
 * One that can't be counted keeps no other from being recorded. Nothing is
 * read while no such goal has a price.
 */
final class RecordGoalsReachedAction
{
    use LooksThroughNewSteps;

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
        $sets = $this->goals->setsInUse($now);
        $wanted = $this->wanted($sets);
        // Nothing is recorded of a visit from before the first set that gives one of them a price.
        $since = collect($sets)->whereIn('id', array_merge(...array_column($wanted, 'sets')))->first()?->created_at;
        $recorded = 0;

        $this->lookThrough('goals_recorded_to', 'goals_record_tries', $since, $deadline, function (array $people) use ($wanted, $now, &$recorded): ?array {
            $failed = [];

            foreach ($wanted as $goalId => ['goal' => $goal, 'sets' => $of]) {
                try {
                    $brought = $this->sample->broughtBy($goal, $people, $now, fn (): array => $this->sample->lastRecorded($goalId, $people));

                    if ($brought === null) {
                        return null;
                    }

                    $recorded += $this->record($goalId, $of, $brought, $now);
                } catch (Throwable $failure) {
                    $failed[$goalId] = $failure;
                }
            }

            return $failed;
        });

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
}
