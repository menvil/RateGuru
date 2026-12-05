<?php

namespace App\Support\Games\Duel;

use App\Enums\GameFlowStepType;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Flow\FlowStepDraft;
use App\Support\Games\Flow\GameFlowRunner;

/**
 * Where a flow with a Duel asks a guest to save: the save block — the
 * sign-up drawn shorter, the providers and an Email button that opens the
 * email form — on the result, while the Duel's save reminder includes the
 * result, and on the Duel's own screens. The page that draws the block, the
 * funnel that counts the form shown and the click that counts the screen
 * all read it here.
 */
final class DuelSaveBlock
{
    /** The save block's screen on the result. */
    public const RESULT = 'result';

    /**
     * Whether a step asks a guest for an account the moment it is entered:
     * its own say, and on the result of a flow with a Duel, the Duel's save
     * reminder too; a Duel, when its ladder — the screen it opens on — holds
     * the save block. (Its gate asks later, when the guest reaches it.)
     *
     * @param  list<FlowStepDraft>  $steps
     */
    public static function asksForAccount(FlowStepDraft $step, array $steps): bool
    {
        if ($step->type === GameFlowStepType::Duel) {
            $duel = DuelStepSettings::of($step->settings);

            return $duel->rungs !== [] && in_array('ladder', $duel->saveScreens, true);
        }

        if (! $step->asksForAccount()) {
            return false;
        }

        // A result hidden until the guest signs up always asks, whatever the Duel's save reminder includes.
        if ($step->hidesResult()) {
            return true;
        }

        $duel = $step->type === GameFlowStepType::FullResult ? self::duelOf($steps) : null;

        return $duel === null || in_array(self::RESULT, $duel->saveScreens, true);
    }

    /**
     * The save block's screen a step's sign-up is drawn as — the result of a
     * flow with a Duel, while the save reminder includes it — or null: the
     * step's own sign-up, or none.
     *
     * @param  list<FlowStepDraft>  $steps
     */
    public static function screenOf(FlowStepDraft $step, array $steps): ?string
    {
        $duel = $step->type === GameFlowStepType::FullResult ? self::duelOf($steps) : null;

        // A hidden result asks whatever the reminder includes, but counts as its screen only while it includes the result.
        return $duel !== null && in_array(self::RESULT, $duel->saveScreens, true) && self::asksForAccount($step, $steps) ? self::RESULT : null;
    }

    /** @param  list<FlowStepDraft>  $steps */
    private static function duelOf(array $steps): ?DuelStepSettings
    {
        $duel = GameFlowRunner::ofType($steps, GameFlowStepType::Duel);

        return $duel === null ? null : DuelStepSettings::of($duel->settings);
    }
}
