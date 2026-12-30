<?php

namespace App\Queries\Traffic;

use App\Enums\BuiltInGoal;
use App\Models\Funnel;
use App\Models\TrafficPriceSet;
use App\Support\Traffic\Worth\PricedGoal;
use Carbon\CarbonImmutable;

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

    /**
     * Every goal something is worth now: those the set in force gives a price,
     * then any other of a set visits still count by.
     *
     * @return list<PricedGoal>
     */
    public function inUse(CarbonImmutable $now): array
    {
        $goals = [];

        foreach ([TrafficPriceSet::current(), ...$this->countingSets($now)] as $set) {
            foreach ($this->in($set) as $priced) {
                $goals[$priced->goal->id] ??= $priced;
            }
        }

        return array_values($goals);
    }

    /**
     * The sets that count by goals a visit of the days a goal is counted from
     * can have come under, the oldest first. None while funnels are switched
     * off.
     *
     * @return list<TrafficPriceSet>
     */
    public function countingSets(CarbonImmutable $now): array
    {
        $since = (int) TrafficPriceSet::query()->where('created_at', '<=', $now->subDays(TrafficChanceSampleQuery::DAYS))->max('id');

        return array_values(TrafficPriceSet::query()->where('by_goals', true)->where('id', '>=', $since)->orderBy('id')->get()
            ->filter(fn (TrafficPriceSet $set): bool => $set->countsByGoals())->all());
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
