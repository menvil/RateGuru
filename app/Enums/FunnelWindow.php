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

    /** The same, where a column has little room. */
    public function short(): string
    {
        return match ($this) {
            self::Visit => 'One visit',
            self::Day => '1 day',
            self::Week => '7 days',
            self::Month => '30 days',
            self::Quarter => '90 days',
        };
    }

    /** What it means for who is counted, to follow how long a person has. */
    public function hint(): string
    {
        return match ($this) {
            self::Visit => 'One visit lasts until '.(int) config('analytics.session_minutes').' minutes pass with nothing done.',
            self::Day => '24 hours from the first step, on any later visit too.',
            self::Week => '7 days from the first step, on any later visit too.',
            self::Month => '30 days from the first step: room for a return on a later day, a first post or activation.',
            self::Quarter => '90 days from the first step, for people who play or read for weeks before they sign up. The share is final only once 90 days have passed.',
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
