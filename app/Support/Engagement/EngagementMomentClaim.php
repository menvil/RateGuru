<?php

namespace App\Support\Engagement;

/**
 * What a page's moment says once it is shown (ClaimEngagementMomentAction):
 * the notice it is of — none, where there is nothing to say — what kind of
 * moment, and what it is of.
 */
final readonly class EngagementMomentClaim
{
    /** @param  array<string, int>  $what  for a new level, the level */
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
