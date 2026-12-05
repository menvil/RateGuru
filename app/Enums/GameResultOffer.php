<?php

namespace App\Enums;

/**
 * What a Full Result that hides the result from a guest offers them under
 * "Not now?", besides signing up: the Duel's challenge, a post to rate, the
 * feed, or playing again — in the order the step sets — and, last, the
 * result without an account.
 */
enum GameResultOffer: string
{
    case Duel = 'duel';
    case Post = 'post';
    case Feed = 'feed';
    case Replay = 'replay';

    /** The step's setting that switches it on. */
    public function setting(): string
    {
        return 'offer_'.$this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Duel => 'The Duel’s challenge',
            self::Post => 'Rate a post',
            self::Feed => 'Go to the feed',
            self::Replay => 'Play again',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $offer): string => $offer->value, self::cases());
    }
}
