<?php

namespace App\Enums;

/** Whom "Tell players about a new duel" tells (docs/architecture/push.md, "Duel pushes"). */
enum PushAudience: string
{
    case Lost = 'lost';
    case Played = 'played';
    case Everyone = 'everyone';

    public function label(): string
    {
        return match ($this) {
            self::Lost => 'Lost a fight in this game',
            self::Played => 'Played this game',
            self::Everyone => 'Everyone with notifications on',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::Lost => 'Those who lost a fight here: the likeliest to come back for a new rival.',
            self::Played => 'Anyone who played any version of this game.',
            self::Everyone => 'Every device with notifications on, whether it played or not.',
        };
    }
}
