<?php

namespace App\Actions\Traffic;

use App\Actions\Traffic\Concerns\LooksThroughNewSteps;
use App\Enums\TrafficEvent;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\AnalyticsMoment;
use App\Models\TrafficConversion;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficVisit;
use App\Queries\Analytics\AnalyticsRollupGate;
use App\Queries\Traffic\TrafficGoalSampleQuery;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Traffic\Postbacks\GoalPostback;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells the networks of the goals of Analytics → Funnels their clicks
 * brought, where a postback rule is on for one: a conversion of the visit's
 * own for each goal, once, and its postback, waiting to be sent — or why none
 * is (PostbackPlanner). For analytics:refresh-visits, right after it wrote
 * the moments (analytics_moments): of whoever took a step since the last time
 * (LooksThroughNewSteps), what they reached is credited to a click as the
 * chances are counted (TrafficGoalSampleQuery) — the steps, their order and
 * the time are the goal's own. A rule of a step before the last is told of
 * the goal as far as that step. What was reached before the rule was switched
 * on, or before the goal was changed, is never told — nor that a click which
 * brought the goal before then brings it again, as it does so once —; nor
 * what a network heard of for another click of the same person, whichever
 * click it is credited to by now. Nothing is read while no rule is on.
 */
final class TellGoalsReachedAction
{
    use LooksThroughNewSteps;

    /**
     * How long after it was reached a goal is still found: it is a minute as
     * a rule. One found later was reached by steps told apart anew since,
     * those before them no longer kept, and not lately at all.
     */
    private const int FOUND_WITHIN_DAYS = 7;

    public function __construct(
        private readonly AnalyticsRollupGate $gate,
        private readonly TrafficGoalSampleQuery $sample,
        private readonly MarkTrafficVisitAction $marks,
    ) {}

    /** How many goals were found of clicks, told or not, until so late (microtime()). */
    public function handle(float $deadline): int
    {
        if (! $this->gate->readsMoments()) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $wanted = $this->wanted();
        $since = array_merge([], ...array_map(fn (array $asked): array => array_map(fn (TrafficPostbackRule $rule): ?CarbonImmutable => $rule->told_since, $asked['rules']), $wanted));
        $found = 0;

        // Nothing older is told of, however long ago the first of the rules was switched on.
        $this->lookThrough('goals_told_to', 'goals_tell_tries', $since === [] ? null : max(min($since), $now->subDays(self::FOUND_WITHIN_DAYS)), $deadline, function (array $people) use ($wanted, $now, &$found): ?array {
            $failed = [];

            foreach ($wanted as ['goal' => $goal, 'rules' => $rules]) {
                try {
                    $brought = $this->sample->broughtBy($goal, $people, $now);

                    if ($brought === null) {
                        return null;
                    }

                    $found += $this->tell($goal, $rules, $brought, $now);
                } catch (Throwable $failure) {
                    $failed[(int) $rules[0]->goal_id] = $failure;
                }
            }

            return $failed;
        });

        return $found;
    }

    /**
     * What is asked: each goal a rule is on for, as far as the step the rule
     * is of, with its rules. None of a goal archived, no longer a goal, or
     * changed to what can't be counted; none while funnels are switched off.
     *
     * @return list<array{goal: FunnelDefinition, rules: non-empty-list<TrafficPostbackRule>}>
     */
    private function wanted(): array
    {
        if (! config('analytics.funnels.enabled')) {
            return [];
        }

        $wanted = [];

        foreach (TrafficPostbackRule::query()->where('event', TrafficEvent::FunnelGoal)->where('enabled', true)->whereNotNull('told_since')->whereRelation('goal', fn ($goal) => $goal->where('is_goal', true)->whereNull('archived_at'))
            ->with('goal')->orderBy('source_id')->orderBy('position')->orderBy('id')->get() as $rule) {
            try {
                $goal = $rule->goal?->counts();
            } catch (InvalidFunnelException) {
                continue;
            }

            if ($goal !== null) {
                $key = $rule->goal_id.'.'.$rule->goal_step;
                $wanted[$key] = ['goal' => $goal->upTo($rule->goal_step ?? count($goal->steps)), 'rules' => [...($wanted[$key]['rules'] ?? []), $rule]];
            }
        }

        return array_values($wanted);
    }

    /**
     * @param  non-empty-list<TrafficPostbackRule>  $rules  of one goal, at one of its steps
     * @param  array<int, array{first: int, last: int}>  $brought  when each visit first got there
     */
    private function tell(FunnelDefinition $goal, array $rules, array $brought, CarbonImmutable $now): int
    {
        $goalId = (int) $rules[0]->goal_id;
        $lately = $now->subDays(self::FOUND_WITHIN_DAYS);
        $found = 0;
        $clicks = $brought === [] ? [] : TrafficVisit::query()->whereIn('id', array_keys($brought))
            ->whereIn('source_id', array_map(fn (TrafficPostbackRule $rule): int => $rule->source_id, $rules))
            ->whereDoesntHave('conversions', fn ($told) => $told->where('goal_key', $goalId))
            ->orderBy('id')->get(['id', 'source_id', 'campaign_id']);

        foreach ($clicks as $click) {
            $at = CarbonImmutable::createFromTimestamp($brought[$click->id]['first'], 'UTC');
            $rule = array_find($rules, fn (TrafficPostbackRule $rule): bool => $rule->source_id === $click->source_id && $rule->isFor($click->campaign_id));

            if ($rule === null || $at->lessThan($lately) || $at->lessThan($rule->told_since)) {
                continue;
            }

            $found += DB::transaction(function () use ($click, $rule, $goalId, $goal, $at): int {
                $visit = TrafficVisit::query()->whereKey($click->id)->lockForUpdate()->first();
                // As it is by now: switched off, or on again from later, while the goals were looked for.
                $on = TrafficPostbackRule::query()->whereKey($rule->id)->where('enabled', true)->where('goal_id', $goalId)->where('told_since', '<=', $at)->first();

                if ($visit === null || $on === null || TrafficConversion::query()->where('visit_id', $visit->id)->where('goal_key', $goalId)->exists() || self::isTold($visit, $goalId, $at)) {
                    return 0;
                }

                $this->marks->goalReached($visit, $on, $at, GoalPostback::endsInAccount($goal));

                return 1;
            });
        }

        return $found;
    }

    /**
     * Whether this very time was told of for another click of the same
     * person: it was credited to that one until it no longer counted — a
     * click whose visitor then signed in to an account they had is a known
     * visitor's.
     */
    private static function isTold(TrafficVisit $visit, int $goalId, CarbonImmutable $at): bool
    {
        $others = TrafficConversion::query()->where('goal_id', $goalId)->where('occurred_at', $at)->where('visit_id', '!=', $visit->id)->pluck('visit_id')->all();

        return $others !== [] && (
            TrafficVisit::query()->whereIn('id', $others)->where('visitor_hash', $visit->visitor_hash)->exists()
            || AnalyticsMoment::query()->whereIn('visit_id', $others)->whereIn('person_key', AnalyticsMoment::query()->where('visit_id', $visit->id)->select('person_key'))->exists()
        );
    }
}
