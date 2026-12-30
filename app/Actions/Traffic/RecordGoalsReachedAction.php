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
use App\Queries\Traffic\TrafficChanceSampleQuery;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Services\Traffic\TrafficVisitWorth;
use App\Support\Analytics\Funnels\FunnelDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Records the goals with a price each visit brought (TrafficVisitGoal), for
 * the visits whose own set of prices counts by goals, and brings what such a
 * visit is worth up to date with it. For analytics:refresh-visits, right
 * after it wrote the moments (analytics_moments): whoever took a step since
 * the last time is looked at again, a few hundred people at a time, and what
 * they reached is credited as the chances are counted (TrafficGoalSampleQuery).
 * A goal is recorded of a visit once, and stays though a visit since would be
 * credited instead. How far it got is kept, so a pass cut short goes on from
 * there. Nothing is read while no visit counts by goals.
 */
final class RecordGoalsReachedAction
{
    /** How many of the moments written since are looked through at a time. */
    private const int MOMENTS = 5000;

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
        $sets = $this->setsInUse($now);
        $wanted = $this->wanted($sets);
        $state = AnalyticsRollupState::query()->whereKey(AnalyticsRollupState::ID);
        $after = $state->value('goals_recorded_to');

        if ($wanted === []) {
            // Begun anew once visits count by goals again: what was done in between isn't theirs.
            $after === null ?: $state->update(['goals_recorded_to' => null]);

            return 0;
        }

        $after = (int) ($after ?? self::before($sets[0]->created_at));
        $recorded = 0;

        do {
            $moments = AnalyticsMoment::query()->where('id', '>', $after)->orderBy('id')->limit(self::MOMENTS)->toBase()->get(['id', 'person_key']);

            if ($moments->isEmpty()) {
                break;
            }

            foreach ($moments->pluck('person_key')->map(fn (mixed $person): int => (int) $person)->unique()->values()->chunk(self::PEOPLE) as $people) {
                foreach ($wanted as $goalId => ['goal' => $goal, 'sets' => $of]) {
                    $recorded += $this->record($goalId, $of, $this->sample->broughtBy($goal, array_values($people->all()), $now) ?? [], $now);
                }
            }

            $after = (int) $moments->last()->id;
            $state->update(['goals_recorded_to' => $after]);
        } while ($moments->count() === self::MOMENTS && microtime(true) < $deadline);

        return $recorded;
    }

    /**
     * The sets that count by goals a visit of the days a goal is counted from
     * can have come under, the oldest first.
     *
     * @return list<TrafficPriceSet>
     */
    private function setsInUse(CarbonImmutable $now): array
    {
        $since = (int) TrafficPriceSet::query()->where('created_at', '<=', $now->subDays(TrafficChanceSampleQuery::DAYS))->max('id');

        return array_values(TrafficPriceSet::query()->where('by_goals', true)->where('id', '>=', $since)->orderBy('id')->get()
            ->filter(fn (TrafficPriceSet $set): bool => $set->countsByGoals())->all());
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
     * @param  list<int>  $sets
     * @param  array<int, int>  $brought  the moment each visit first did
     */
    private function record(int $goalId, array $sets, array $brought, CarbonImmutable $now): int
    {
        if ($brought === []) {
            return 0;
        }

        $new = TrafficVisit::query()->whereIn('id', array_keys($brought))->whereIn('price_set_id', $sets)
            ->whereDoesntHave('goals', fn ($recorded) => $recorded->where('goal_id', $goalId))
            ->orderBy('id')->pluck('id');
        $recorded = 0;

        foreach ($new as $visitId) {
            DB::transaction(function () use ($visitId, $goalId, $brought, $now, &$recorded): void {
                $visit = TrafficVisit::query()->whereKey($visitId)->lockForUpdate()->first();

                if ($visit === null) {
                    return;
                }

                TrafficVisitGoal::query()->create(['visit_id' => $visit->id, 'goal_id' => $goalId, 'reached_at' => CarbonImmutable::createFromTimestamp($brought[$visit->id], 'UTC')]);
                $values = $this->worth->values($visit, $now);
                $visit->forceFill(['value_real' => $values['real'], 'value_expected' => $values['expected']])->save();
                // The visit's day can be long past: Analytics reads it again.
                $this->analytics->handle($visit->network_day, $now);
                $recorded++;
            });
        }

        return $recorded;
    }

    /** The last moment before those of a day on. */
    private static function before(CarbonImmutable $at): int
    {
        $first = AnalyticsMoment::query()->where('day', '>=', $at->utc()->toDateString())->min('id');

        return $first === null ? (int) AnalyticsMoment::query()->max('id') : (int) $first - 1;
    }
}
