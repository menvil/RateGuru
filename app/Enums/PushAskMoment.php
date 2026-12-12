<?php

namespace App\Enums;

/**
 * The good moments the site asks a person to turn notifications on at
 * (docs/architecture/push.md, "Asking") — never on a page's load.
 */
enum PushAskMoment: string
{
    case Result = 'result';
    case Duel = 'duel';
    case Votes = 'votes';
    case Visit = 'visit';

    public function label(): string
    {
        return match ($this) {
            self::Result => 'After a game result',
            self::Duel => 'After a duel win',
            self::Votes => 'After the 5th vote in the feed',
            self::Visit => 'On a visit on another day',
        };
    }

    /** Which of the window's texts it shows: a game's, the feed's, or the general one. */
    public function text(): string
    {
        return match ($this) {
            self::Result, self::Duel => 'game',
            self::Votes => 'feed',
            self::Visit => 'any',
        };
    }
}
