<?php

namespace App\Support\Games\Duel;

use App\Enums\GameDuelGateMode;
use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Snapshot\SnapshotDuel;

/**
 * Where a player stands on a version's Duel, worked out from its fights
 * alone — nothing of the screen is stored, so a reload, or a return from a
 * sign-in, lands where the fights say:
 *
 * - no fight yet: the ladder, its first rival next;
 * - a fight under way: that fight;
 * - a fight won: the win, the next rival after it, or the ladder beaten when
 *   the boss fell;
 * - a fight lost: the loss, with a rematch while the rival has rematches left
 *   and a rematch set it answered that this attempt hasn't played with it.
 *
 * A guest meets the gate on the way on from a win to the rival it stands
 * before (`gated`); whether they may fight on without an account is the
 * gate's mode.
 */
final readonly class DuelLadderState
{
    /**
     * @param  DuelFight|null  $current  the attempt's last fight
     * @param  int|null  $next  the rival a fight would face next, by its place
     * @param  string|null  $rematch  the set a rematch would be played on
     */
    private function __construct(
        public GameDuelPhase $phase,
        public ?DuelFight $current,
        public ?int $next,
        public ?string $rematch,
        public bool $gated,
        public int $rungs,
    ) {}

    /**
     * @param  list<DuelFight>  $fights  the attempt's fights, in the order they began
     */
    public static function of(SnapshotDuel $duel, DuelStepSettings $settings, array $fights, bool $hasAccount): self
    {
        $last = $fights === [] ? null : $fights[count($fights) - 1];
        $rungs = count($duel->rungs);

        // No gate stands before the first rival: a gate is met on the way on from a win.
        if ($last === null) {
            return new self(GameDuelPhase::Ladder, null, $rungs > 0 ? 0 : null, null, false, $rungs);
        }

        if ($last->status === GameDuelStatus::Started) {
            return new self(GameDuelPhase::Round, $last, null, null, false, $rungs);
        }

        if ($last->status === GameDuelStatus::Won) {
            $next = $rungs > $last->rung + 1 ? $last->rung + 1 : null;
            $gated = $next !== null && ! $hasAccount && $settings->gateAt($rungs) === $next;

            return new self($next === null ? GameDuelPhase::Champion : GameDuelPhase::Won, $last, $next, null, $gated, $rungs);
        }

        return new self(GameDuelPhase::Lost, $last, null, self::rematchSet($duel, $settings, $fights, $last), false, $rungs);
    }

    /**
     * Whether a guest may start the next fight now: anyone with an account,
     * and a guest past the gate only while the gate lets them fight on.
     */
    public static function mayStart(self $state, DuelStepSettings $settings): bool
    {
        return ! $state->gated || $settings->gateMode === GameDuelGateMode::PlayUnsaved;
    }

    /**
     * The set a rematch after this loss is played on: the first rematch set
     * the rival answered that this attempt hasn't fought it on — none once
     * the rival's rematches are spent.
     *
     * @param  list<DuelFight>  $fights
     */
    private static function rematchSet(SnapshotDuel $duel, DuelStepSettings $settings, array $fights, DuelFight $lost): ?string
    {
        $used = count(array_filter($fights, fn (DuelFight $fight): bool => $fight->rung === $lost->rung && $fight->rematch));

        if ($used >= $settings->rematches) {
            return null;
        }

        $played = array_map(fn (DuelFight $fight): string => $fight->set, array_filter($fights, fn (DuelFight $fight): bool => $fight->persona === $lost->persona));

        foreach ($duel->rematchSets as $key) {
            if (! in_array($key, $played, true) && $duel->set($key)?->persona($lost->persona) !== null) {
                return $key;
            }
        }

        return null;
    }
}
