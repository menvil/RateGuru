<?php

namespace App\Support\Traffic\Postbacks;

use App\Enums\BuiltInGoal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\TrafficEvent;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\Funnel;
use App\Queries\Users\UnconfirmedAccountsQuery;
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

    /** Whether the site's own milestone tells of the goal as well, so its network isn't told by both: of an account, whoever confirmed one. */
    public static function isToldBy(TrafficEvent $event, Funnel $goal): bool
    {
        return $event === TrafficEvent::Account && $goal->built_in === BuiltInGoal::Account;
    }

    /** Whether what ends it is an account confirmed, which counts for a click some days after its window too. */
    public static function endsInAccount(FunnelDefinition $goal): bool
    {
        return $goal->order === FunnelOrder::InOrder && array_last($goal->steps)->type === FunnelStepType::Confirmed;
    }

    /**
     * For how many hours after a click its network can be told of it: while
     * the source counts the click, and the days an account confirmed has after
     * that — but no longer than the network keeps the click's ID.
     */
    public static function takes(FunnelDefinition $goal, int $attributionDays, ?int $clickIdHours): int
    {
        $hours = ($attributionDays + (self::endsInAccount($goal) ? UnconfirmedAccountsQuery::GRACE_DAYS : 0)) * 24;

        return $clickIdHours === null || $clickIdHours <= 0 ? $hours : min($hours, $clickIdHours);
    }

    public static function canStopAt(Funnel $goal, int $step): bool
    {
        return in_array($step, self::stops($goal), true);
    }
}
