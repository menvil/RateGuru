<?php

namespace App\Enums;

/**
 * Where a duel ladder asks a guest for an account before going on: before
 * the boss, the last rival; before the second rival; or never.
 */
enum GameDuelGate: string
{
    case BeforeBoss = 'before_boss';
    case BeforeSecond = 'before_second';
    case Never = 'never';

    public function label(): string
    {
        return match ($this) {
            self::BeforeBoss => 'Before the boss',
            self::BeforeSecond => 'Before the second rival',
            self::Never => 'Never',
        };
    }
}
