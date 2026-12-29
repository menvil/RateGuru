<?php

namespace App\Enums;

/** Whether the steps of a funnel count one after another, or in whatever order they were done. */
enum FunnelOrder: string
{
    case InOrder = 'in_order';
    case AnyOrder = 'any_order';

    public function label(): string
    {
        return match ($this) {
            self::InOrder => 'In this order',
            self::AnyOrder => 'In any order',
        };
    }
}
