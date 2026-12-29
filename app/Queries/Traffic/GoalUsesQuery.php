<?php

namespace App\Queries\Traffic;

use App\Models\TrafficCampaign;

/**
 * What a goal of Analytics → Funnels is used by: the campaigns judged by it,
 * those archived too, as they come back with their next click. One in use is
 * archived rather than deleted, and stays a goal.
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
