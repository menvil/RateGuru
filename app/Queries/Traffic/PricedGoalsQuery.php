<?php

namespace App\Queries\Traffic;

use App\Enums\BuiltInGoal;
use App\Models\Funnel;
use App\Models\TrafficPriceSet;
use App\Support\Traffic\Worth\PricedGoal;

/**
 * The goals that have a price in a set of prices: a confirmed account, a
 * first post and coming back, whose prices are the set's own columns, then
 * every other given one, by name — one archived since too, until its price is
 * taken off. None while funnels are switched off.
 */
final class PricedGoalsQuery
{
    /** @return list<PricedGoal> */
    public function in(TrafficPriceSet $set): array
    {
        if (! config('analytics.funnels.enabled')) {
            return [];
        }

        $prices = $set->goalPrices();
        $columns = array_filter(array_combine(array_map(fn (BuiltInGoal $goal): string => $goal->value, BuiltInGoal::cases()), array_map(fn (BuiltInGoal $goal): ?string => $goal->price(), BuiltInGoal::cases())));
        $found = Funnel::query()->where('is_goal', true)
            ->where(fn ($either) => $either->whereIn('built_in', array_keys($columns))->orWhereIn('id', array_keys($prices)))
            ->orderBy('name')->orderBy('id')->get();
        $own = $found->filter(fn (Funnel $goal): bool => $goal->built_in?->price() !== null)
            ->sortBy(fn (Funnel $goal): int => (int) array_search($goal->built_in?->value, array_keys($columns), true))
            ->map(fn (Funnel $goal): PricedGoal => new PricedGoal($goal, (string) $set->getAttribute((string) $goal->built_in?->price())));
        $others = $found->filter(fn (Funnel $goal): bool => $goal->built_in?->price() === null)
            ->map(fn (Funnel $goal): PricedGoal => new PricedGoal($goal, $prices[$goal->id]));

        return [...$own->values()->all(), ...$others->values()->all()];
    }

    /** @return array<int, string> the price of each goal that has one now */
    public function prices(): array
    {
        $prices = [];

        foreach ($this->in(TrafficPriceSet::current()) as $priced) {
            $prices[$priced->goal->id] = $priced->price;
        }

        return $prices;
    }
}
