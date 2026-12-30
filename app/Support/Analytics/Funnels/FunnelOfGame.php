<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\FunnelStepType;
use App\Enums\GameScale;
use Illuminate\Support\Str;

/**
 * The funnel a game's own page begins (New funnel with this game): from its
 * start to a sign-up, by way of a round early on and the result. Pure.
 */
final class FunnelOfGame
{
    /** The round it asks for, of a game long enough. */
    private const int ROUND = 3;

    /**
     * @param  GameScale|null  $scale  of the version asked, none of a game without one; and how many of its marks it has
     */
    public static function toSignUp(int $game, ?GameScale $scale, int $marks): FunnelDefinition
    {
        $in = fn (FunnelStepType $type, array $narrowed = []): FunnelStep => FunnelStep::of($type, ['game' => $game, ...$narrowed]);
        $halfway = $scale?->halfway($marks);

        return new FunnelDefinition(array_values(array_filter([
            $in(FunnelStepType::GameStarted),
            // Of a short game its middle round.
            $halfway === null ? null : $in(FunnelStepType::RoundReached, ['at' => min(self::ROUND, $halfway)]),
            $in(FunnelStepType::ResultSeen),
            FunnelStep::of(FunnelStepType::SignedUp),
        ])));
    }

    /** Cut as a campaign's name is: what it is the start of is still said. */
    public static function name(string $game): string
    {
        return Str::limit($game, 99, '…').' → sign-up';
    }
}
