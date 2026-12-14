<?php

namespace App\Support\Engagement;

/**
 * What a page's moment says once it is shown (ClaimEngagementMomentAction):
 * the notice it is of — none, where there is nothing to say — what kind of
 * moment (a new level, a medal, the medals told together) and what it is of.
 */
final readonly class EngagementMomentClaim
{
    /** @param  array<string, int>  $what  the level; the medal and its tier; how many medals */
    public function __construct(public ?string $notice = null, public string $kind = '', public array $what = []) {}

    public function shows(): bool
    {
        return $this->notice !== null;
    }

    /** The level a new level's moment says. */
    public function level(): int
    {
        return $this->what['level'] ?? 0;
    }
}
