<?php

namespace App\Enums;

/**
 * What a guest who says Not now at a duel ladder's gate may do: fight on
 * without saving, asked again after the fight, or only go on with an
 * account, the ladder then ending for them.
 */
enum GameDuelGateMode: string
{
    case PlayUnsaved = 'play_unsaved';
    case AccountOnly = 'account_only';

    public function label(): string
    {
        return match ($this) {
            self::PlayUnsaved => 'Fight on without saving',
            self::AccountOnly => 'Go on only with an account',
        };
    }
}
