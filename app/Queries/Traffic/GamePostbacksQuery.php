<?php

namespace App\Queries\Traffic;

use App\Contracts\Games\FlowGoal;
use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackStatus;
use App\Enums\TrafficSourceStatus;
use App\Enums\TrafficSourceType;
use App\Models\Game;
use App\Models\TrafficPostback;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficPriceSet;
use App\Support\Games\Flow\ListedGoal;
use App\Support\Traffic\Worth\TrafficStep;

/**
 * The postbacks that are on and send something of a game: of which of its
 * steps each tells, the least and the most it sends across devices and country
 * groups, and whether the last of it failed.
 */
final class GamePostbacksQuery
{
    public function __construct(private readonly GameWorthQuery $worth, private readonly PricedGoalsQuery $prices) {}

    /**
     * @param  list<FlowGoal>  $goals  the goals a Goal postback sends: a step each or, of Analytics → Funnels, a price of its own
     * @param  list<string>  $groups  the keys of the country groups
     * @return list<array{rule: TrafficPostbackRule, steps: list<string>, low: float, high: float, failing: bool}>
     */
    public function of(Game $game, int $rounds, array $goals, array $groups): array
    {
        $goalSteps = array_values(array_unique(array_filter(array_map(fn (FlowGoal $goal): ?string => $goal->step(), $goals))));
        $listed = array_values(array_filter($goals, fn (FlowGoal $goal): bool => $goal instanceof ListedGoal));
        $prices = $listed === [] ? [] : $this->prices->prices();
        $percents = array_column(TrafficPriceSet::current()->country_groups, 'percent');
        $rules = TrafficPostbackRule::query()
            ->where('enabled', true)
            ->whereHas('source', fn ($query) => $query->where('status', TrafficSourceStatus::Active->value)->where('type', TrafficSourceType::Network->value))
            ->with('source:id,name')
            ->addSelect(['last_status' => TrafficPostback::query()->select('status')->whereColumn('rule_id', 'traffic_postback_rules.id')->orderByDesc('id')->limit(1)])
            ->orderBy('source_id')->orderBy('position')
            ->get();
        $slices = [];
        $sent = [];

        foreach ($rules as $rule) {
            $steps = self::steps($rule, $rounds, $goalSteps);
            $own = $rule->event === TrafficEvent::Goal ? $listed : [];

            if ($steps === [] && $own === []) {
                continue;
            }

            $slices[$rule->source_id] ??= $this->slices($game, $rounds, (int) $rule->source_id, $groups);
            $amounts = self::amounts($slices[$rule->source_id], $steps);

            foreach ($own as $goal) {
                $price = $prices[$goal->id] ?? null;
                // Without a price it sends what the visit is worth by then, as any goal without one does: from nothing to its best step.
                $amounts = [...$amounts, ...$price === null
                    ? self::amounts($slices[$rule->source_id], self::settledSteps($rounds, null))
                    : array_map(fn (int $percent): float => (float) $price * $percent / 100, $percents)];
            }

            $sent[] = [
                'rule' => $rule,
                'steps' => $steps,
                'low' => $amounts === [] ? 0.0 : min($amounts),
                'high' => $amounts === [] ? 0.0 : max($amounts),
                'failing' => $rule->getAttribute('last_status') === TrafficPostbackStatus::Failed->value,
            ];
        }

        return $sent;
    }

    /**
     * The steps of the game a rule tells of.
     *
     * @param  list<string>  $goalSteps
     * @return list<string>
     */
    private static function steps(TrafficPostbackRule $rule, int $rounds, array $goalSteps): array
    {
        $step = TrafficStep::ofEvent($rule->event, $rounds);

        return match ($rule->event) {
            TrafficEvent::Goal => $goalSteps,
            // A settled visit tells the best step it reached: any of them, from the rule's floor up.
            TrafficEvent::Settled => self::settledSteps($rounds, $rule->needs_event),
            default => $step === null ? [] : [$step],
        };
    }

    /**
     * What each step is worth for a source, by device and country group.
     *
     * @param  list<string>  $groups
     * @return list<array<string, float>>
     */
    private function slices(Game $game, int $rounds, int $sourceId, array $groups): array
    {
        $slices = [];

        foreach (['mobile', 'desktop'] as $device) {
            foreach ([null, ...$groups] as $group) {
                $slices[] = array_map(fn (array $step): float => (float) (string) $step['value'], $this->worth->slice($game, $rounds, $sourceId, null, $device, $group)['steps']);
            }
        }

        return $slices;
    }

    /**
     * @param  list<array<string, float>>  $slices
     * @param  list<string>  $steps
     * @return list<float>
     */
    private static function amounts(array $slices, array $steps): array
    {
        return array_merge([], ...array_map(fn (array $slice): array => array_map(fn (string $step): float => $slice[$step] ?? 0.0, $steps), $slices));
    }

    /**
     * The steps a Visit settled rule can tell: every step of the game from
     * the rule's floor up, the account always — never a sign-in, whose
     * visitor is a known one and never told to a network.
     *
     * @return list<string>
     */
    private static function settledSteps(int $rounds, ?TrafficEvent $floor): array
    {
        $steps = TrafficStep::all($rounds);
        $from = match ($floor) {
            null, TrafficEvent::Opened => 'opened',
            TrafficEvent::Halfway => TrafficStep::halfway($rounds),
            TrafficEvent::Goal, TrafficEvent::Account => 'account',
            default => TrafficStep::ofEvent($floor, $rounds) ?? 'opened',
        };
        $at = array_search($from, $steps, true);

        return array_values(array_diff(array_unique([...($at === false ? [] : array_slice($steps, (int) $at)), 'account']), ['login']));
    }
}
