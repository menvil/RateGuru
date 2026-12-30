<?php

namespace App\Support\Traffic\Worth;

use App\Enums\FunnelStepType;
use App\Support\Analytics\Funnels\FunnelDefinition;

/**
 * How long after it came, or after the click that held it let it go, a visit
 * can still bring a goal.
 */
final class GoalTime
{
    /** The longest any goal can take: three months, from a first post a month and two weeks after the visit. */
    public const int LONGEST_DAYS = 90 + VisitValue::UNPAID_CLOSES_AFTER_DAYS + VisitValue::POST_BONUS_DAYS;

    public static function days(FunnelDefinition $goal): int
    {
        return ($goal->window->days() ?? 0) + self::beginsWithin($goal);
    }

    /**
     * How many days after a visit an attempt that counts for it can begin:
     * none of a goal that begins on the visit itself. An account's own steps
     * count for the visit it was signed up from, however long after.
     */
    private static function beginsWithin(FunnelDefinition $goal): int
    {
        return match ($goal->steps[0]->type) {
            FunnelStepType::SignedUp, FunnelStepType::Confirmed => VisitValue::UNPAID_CLOSES_AFTER_DAYS,
            FunnelStepType::Activated, FunnelStepType::FirstPost => VisitValue::UNPAID_CLOSES_AFTER_DAYS + VisitValue::POST_BONUS_DAYS,
            default => 0,
        };
    }
}
