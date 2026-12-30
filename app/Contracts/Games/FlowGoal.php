<?php

namespace App\Contracts\Games;

use App\Enums\GameMilestone;

/**
 * The goal of a flow: one of those the game counts itself, the moment they
 * are reached (GameFlowGoal), or one of Analytics → Funnels, found in the
 * steps of the visits a minute or two later (ListedGoal). Analytics, version
 * comparison and postbacks count either the same, at most once per attempt.
 * Whether a flow has a way to it, FlowGoalRules says.
 */
interface FlowGoal
{
    /** The one word it is chosen by, and recorded under: in an event of the attempt, and a conversion. */
    public function key(): string;

    public function label(): string;

    /** What makes it count, as the editor explains it. */
    public function counts(): string;

    public function icon(): string;

    /** The game milestone that reaches it; null for one no moment of the game does alone. */
    public function milestone(): ?GameMilestone;

    /** The step of the traffic tracker it is worth as; null for one of the list, which has a price of its own or none. */
    public function step(): ?string;

    /** Whether the other is the same goal and counts the same. */
    public function is(self $other): bool;
}
