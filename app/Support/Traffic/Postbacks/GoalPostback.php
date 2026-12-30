<?php

namespace App\Support\Traffic\Postbacks;

use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\Funnel;
use App\Support\Analytics\Funnels\FunnelDefinition;

/**
 * When a network can be told of a goal of Analytics → Funnels: once it is
 * reached, or at a step on the way — one between its first and its last, and
 * only where the steps are in order, or there is no way to be so far along.
 */
final class GoalPostback
{
    /** @return list<int> the steps on the way it can be told at, as how many of them are enough */
    public static function stops(Funnel $goal): array
    {
        try {
            $counts = $goal->counts();
        } catch (InvalidFunnelException) {
            return [];
        }

        return $counts->order === FunnelOrder::InOrder && count($counts->steps) > 2 ? range(2, count($counts->steps) - 1) : [];
    }

    /** Whether what ends it is an account confirmed, which counts for a click some days after its window too. */
    public static function endsInAccount(FunnelDefinition $goal): bool
    {
        return $goal->order === FunnelOrder::InOrder && array_last($goal->steps)->type === FunnelStepType::Confirmed;
    }

    public static function canStopAt(Funnel $goal, int $step): bool
    {
        return in_array($step, self::stops($goal), true);
    }
}
