<?php

namespace App\Enums;

/**
 * What Full Result shows an anonymous visitor: the result, with sign-up
 * beside it, or a lock in its place until they sign up — the sign-up under
 * it, and what else the step offers them meanwhile.
 */
enum GameGuestResult: string
{
    case Shown = 'shown';
    case Hidden = 'hidden';

    public function label(): string
    {
        return match ($this) {
            self::Shown => 'Shown, with sign-up beside it',
            self::Hidden => 'Hidden until they sign up',
        };
    }
}
