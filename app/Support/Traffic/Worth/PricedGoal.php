<?php

namespace App\Support\Traffic\Worth;

use App\Models\Funnel;

/**
 * A goal with a price in a set of prices: one of the three a set has columns
 * for — a confirmed account, a first post, coming back — or any other an
 * administrator gave a price.
 */
final readonly class PricedGoal
{
    /** @param  string  $price  as the set has it */
    public function __construct(public Funnel $goal, public string $price) {}

    /** What reaching it is worth at the prices given: those of a slice, whose account price can be a source's own (WorthPrices). */
    public function priceAt(WorthPrices $prices): string
    {
        return match ($this->goal->built_in?->price()) {
            'account_price' => $prices->accountPrice,
            'post_bonus' => $prices->postBonus,
            'returned_bonus' => $prices->returnedBonus,
            default => $this->price,
        };
    }

    /** Whether a visit's own marks tell that it brought the goal: an account, its first post and its return. */
    public function isMarkedOnVisit(): bool
    {
        return $this->goal->built_in?->price() !== null;
    }
}
