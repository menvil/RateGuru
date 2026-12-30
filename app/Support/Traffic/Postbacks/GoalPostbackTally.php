<?php

namespace App\Support\Traffic\Postbacks;

use App\Enums\GoalPostbackOutcome;
use App\Models\TrafficPostbackRule;
use App\Queries\Traffic\GoalPostbacksQuery;

/**
 * The clicks that brought a goal by the postback they were told by, or would
 * have been: a click one was sent of is of that one, for as long as it is
 * there, and a click none was sent of, of the first that is for it. Those of
 * no postback there is any more are kept by their source. Pure.
 *
 * @phpstan-import-type Outcome from GoalPostbacksQuery
 *
 * @phpstan-type Tally array{reached: int, sent: int, waiting: int, late: int, notSent: int, forgotten: int}
 */
final readonly class GoalPostbackTally
{
    /**
     * @param  list<TrafficPostbackRule>  $rules  those that send first of a source's
     * @param  array<int, array<string, int>>  $told  by rule, then by what became of the clicks
     * @param  array<int, array<string, int>>  $gone  the same by source, of no rule there is
     */
    private function __construct(public array $rules, private array $told, private array $gone) {}

    /**
     * @param  list<TrafficPostbackRule>  $rules
     * @param  list<Outcome>  $outcomes
     */
    public static function of(array $rules, array $outcomes): self
    {
        // A click none was sent of doesn't say which it was of: of two it could be, one on, and then one for its campaign alone.
        usort($rules, fn (TrafficPostbackRule $one, TrafficPostbackRule $other): int => [$one->source_id, ! $one->enabled, $one->campaign_id === null, $one->id] <=> [$other->source_id, ! $other->enabled, $other->campaign_id === null, $other->id]);
        $told = $gone = [];

        foreach ($outcomes as $outcome) {
            $rule = array_find($rules, fn (TrafficPostbackRule $rule): bool => $rule->source_id === $outcome['source'] && $rule->isFor($outcome['campaign']) && ($outcome['status'] === null || $rule->id === $outcome['rule']));
            $became = GoalPostbackOutcome::of($outcome['skip'], $outcome['status'], $outcome['longAgo'])->value;

            if ($rule === null) {
                $gone[$outcome['source']][$became] = ($gone[$outcome['source']][$became] ?? 0) + $outcome['clicks'];
            } else {
                $told[$rule->id][$became] = ($told[$rule->id][$became] ?? 0) + $outcome['clicks'];
            }
        }

        return new self($rules, $told, $gone);
    }

    /** @return Tally */
    public function ofRule(int $ruleId): array
    {
        return self::figures($this->told[$ruleId] ?? []);
    }

    /** @return array<int, Tally> of no postback there is any more, by source */
    public function ofNone(): array
    {
        return array_map(self::figures(...), $this->gone);
    }

    /**
     * @param  array<string, int>  $clicks
     * @return Tally
     */
    private static function figures(array $clicks): array
    {
        return [
            'reached' => array_sum($clicks),
            'sent' => $clicks[GoalPostbackOutcome::Sent->value] ?? 0,
            'waiting' => $clicks[GoalPostbackOutcome::Waiting->value] ?? 0,
            'late' => $clicks[GoalPostbackOutcome::Late->value] ?? 0,
            'notSent' => $clicks[GoalPostbackOutcome::NotSent->value] ?? 0,
            'forgotten' => $clicks[GoalPostbackOutcome::Forgotten->value] ?? 0,
        ];
    }
}
