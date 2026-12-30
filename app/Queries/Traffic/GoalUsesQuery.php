<?php

namespace App\Queries\Traffic;

use App\Models\GameFlow;
use App\Models\TrafficCampaign;
use App\Models\TrafficPostbackRule;
use App\Models\TrafficPriceSet;

/**
 * What a goal of Analytics → Funnels is used by: the campaigns judged by it,
 * those archived too, as they come back with their next click, the networks a
 * postback rule tells of it, on or off, the flows of games that have it, and
 * the prices in force, when it has one. One in use is archived rather than
 * deleted, and stays a goal. A published version of a game is no use of it: it
 * keeps what the goal counted (ListedGoal).
 */
final class GoalUsesQuery
{
    /**
     * @param  list<int>|null  $goalIds  those asked about; every one with none given
     * @return array<int, non-empty-list<string>> by goal, each campaign that has it as the admin names it with its source, a goal nothing uses left out
     */
    public function campaigns(?array $goalIds = null): array
    {
        $uses = [];

        foreach (TrafficCampaign::query()
            ->with('source:id,name')
            ->when($goalIds === null, fn ($query) => $query->whereNotNull('goal_id'), fn ($query) => $query->whereIn('goal_id', $goalIds))
            ->orderByDesc('first_click_at')
            ->orderByDesc('id')
            ->get(['id', 'source_id', 'external_id', 'name', 'goal_id']) as $campaign) {
            $uses[(int) $campaign->goal_id][] = $campaign->source->name.' · '.$campaign->label();
        }

        return $uses;
    }

    /**
     * @param  list<int>|null  $goalIds  those asked about; every one with none given
     * @return array<int, non-empty-list<string>> by goal, each network with a postback of it, by name
     */
    public function networks(?array $goalIds = null): array
    {
        $uses = [];

        foreach (TrafficPostbackRule::query()->with('source:id,name')
            ->when($goalIds === null, fn ($query) => $query->whereNotNull('goal_id'), fn ($query) => $query->whereIn('goal_id', $goalIds))
            ->orderBy('source_id')->get(['id', 'source_id', 'goal_id']) as $rule) {
            $uses[(int) $rule->goal_id][(int) $rule->source_id] = (string) $rule->source?->name;
        }

        return array_map(array_values(...), $uses);
    }

    /**
     * @param  list<int>|null  $goalIds  those asked about; every one with none given
     * @return array<int, non-empty-list<string>> by goal, each flow that has it as the admin names it with its game, one archived too: it can be brought back
     */
    public function flows(?array $goalIds = null): array
    {
        $uses = [];

        foreach (GameFlow::query()->with('game:id,title')
            ->when($goalIds === null, fn ($query) => $query->whereNotNull('goal_id'), fn ($query) => $query->whereIn('goal_id', $goalIds))
            ->orderBy('game_id')->orderBy('position')->orderBy('id')->get(['id', 'game_id', 'name', 'goal_id']) as $flow) {
            $uses[(int) $flow->goal_id][] = $flow->game->title.' · '.$flow->name;
        }

        return $uses;
    }

    /** @return array<int, string> the price of each goal that has one among the prices in force, but the three with a column of their own */
    public function prices(): array
    {
        return TrafficPriceSet::current()->goalPrices();
    }

    /**
     * Why a goal can't be deleted now, and what can be done instead; null of one that can.
     *
     * @param  list<string>  $campaigns  those judged by it
     * @param  list<string>  $networks  those with a postback of it
     * @param  list<string>  $flows  those of games that have it
     */
    public static function keeps(array $campaigns, array $networks, array $flows, bool $priced, bool $archived): ?string
    {
        return match (true) {
            $campaigns !== [] => 'The goal of '.self::named($campaigns).'. '.($archived ? 'Give them another first' : 'Archive it instead'),
            $flows !== [] => 'The goal of '.self::named($flows).'. '.($archived ? 'Give them another first' : 'Archive it instead'),
            $networks !== [] => 'It has a postback to '.self::named($networks).'. '.($archived ? 'Remove that in Traffic sources first' : 'Archive it instead'),
            $priced => 'It has a price. Take it off in Traffic sources → Value first',
            default => null,
        };
    }

    /**
     * The campaigns, networks or flows as a sentence names them: the first few, and how many more.
     *
     * @param  non-empty-list<string>  $names
     */
    public static function named(array $names): string
    {
        $more = count($names) - 3;

        return implode(', ', array_map(fn (string $name): string => '“'.$name.'”', array_slice($names, 0, 3))).($more > 0 ? ' and '.$more.' more' : '');
    }
}
