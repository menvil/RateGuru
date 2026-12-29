<?php

namespace App\Enums;

/** How long a person has for every step of a funnel, counted from the first of them. */
enum FunnelWindow: string
{
    case Visit = 'visit';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';

    public function label(): string
    {
        return match ($this) {
            self::Visit => 'Within one visit',
            self::Day => 'Within 1 day',
            self::Week => 'Within 7 days',
            self::Month => 'Within 30 days',
            self::Quarter => 'Within 90 days',
        };
    }

    /** Its length in days of 24 hours; none of one visit, which lasts as long as the visit does. */
    public function days(): ?int
    {
        return match ($this) {
            self::Visit => null,
            self::Day => 1,
            self::Week => 7,
            self::Month => 30,
            self::Quarter => 90,
        };
    }
}
