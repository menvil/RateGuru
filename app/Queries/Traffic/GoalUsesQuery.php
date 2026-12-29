<?php

namespace App\Queries\Traffic;

use App\Models\TrafficCampaign;
use App\Models\TrafficPriceSet;

/**
 * What a goal of Analytics → Funnels is used by: the campaigns judged by it,
 * those archived too, as they come back with their next click, and the prices
 * in force, when it has one. One in use is archived rather than deleted, and
 * stays a goal.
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

    /** @return array<int, string> the price of each goal that has one among the prices in force, but the three with a column of their own */
    public function prices(): array
    {
        return TrafficPriceSet::current()->goalPrices();
    }

    /**
     * Why a goal can't be deleted now, and what can be done instead; null of one that can.
     *
     * @param  list<string>  $campaigns  those judged by it
     */
    public static function keeps(array $campaigns, bool $priced, bool $archived): ?string
    {
        return match (true) {
            $campaigns !== [] => 'The goal of '.self::named($campaigns).'. '.($archived ? 'Give them another first' : 'Archive it instead'),
            $priced => 'It has a price. Take it off in Traffic sources → Value first',
            default => null,
        };
    }

    /**
     * The campaigns as a sentence names them: the first few, and how many more.
     *
     * @param  non-empty-list<string>  $campaigns
     */
    public static function named(array $campaigns): string
    {
        $more = count($campaigns) - 3;

        return implode(', ', array_map(fn (string $campaign): string => '“'.$campaign.'”', array_slice($campaigns, 0, 3))).($more > 0 ? ' and '.$more.' more' : '');
    }
}
