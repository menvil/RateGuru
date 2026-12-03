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
 * A guest meets the gate before the rival it stands before; whether they may
 * fight on without an account is the gate's mode.
 */
final readonly class DuelLadderState
{
    /**
     * @param  array{id: int, rung: int, persona: int, set: string, target: int, rematch: bool, status: GameDuelStatus, matches: int, answered: int}|null  $current  the attempt's last fight
     * @param  int|null  $next  the rival a fight would face next, by its place
     * @param  string|null  $rematch  the set a rematch would be played on
     */
    private function __construct(
        public GameDuelPhase $phase,
        public ?array $current,
        public ?int $next,
        public ?string $rematch,
        public bool $gated,
        public int $rungs,
    ) {}

    /**
     * @param  list<array{id: int, rung: int, persona: int, set: string, target: int, rematch: bool, status: GameDuelStatus, matches: int, answered: int}>  $fights  the attempt's fights, in the order they began
     */
    public static function of(SnapshotDuel $duel, DuelStepSettings $settings, array $fights, bool $hasAccount): self
    {
        $last = $fights === [] ? null : $fights[count($fights) - 1];
        $rungs = count($duel->rungs);
        $gateAt = self::gateAt($settings, $rungs);
        $gatedAt = fn (?int $rung): bool => $rung !== null && ! $hasAccount && $gateAt === $rung;

        if ($last === null) {
            return new self($gatedAt(0) ? GameDuelPhase::Gate : GameDuelPhase::Ladder, null, $rungs > 0 ? 0 : null, null, $gatedAt(0), $rungs);
        }

        if ($last['status'] === GameDuelStatus::Started) {
            return new self(GameDuelPhase::Round, $last, null, null, false, $rungs);
        }

        if ($last['status'] === GameDuelStatus::Won) {
            $next = $rungs > $last['rung'] + 1 ? $last['rung'] + 1 : null;

            return new self($next === null ? GameDuelPhase::Champion : GameDuelPhase::Won, $last, $next, null, $gatedAt($next), $rungs);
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

    /** The rival a gate stands before, by place, on a ladder of this many. */
    private static function gateAt(DuelStepSettings $settings, int $rungs): ?int
    {
        return $settings->gateAt($rungs);
    }

    /**
     * The set a rematch after this loss is played on: the first rematch set
     * the rival answered that this attempt hasn't fought it on — none once
     * the rival's rematches are spent.
     *
     * @param  list<array{id: int, rung: int, persona: int, set: string, target: int, rematch: bool, status: GameDuelStatus, matches: int, answered: int}>  $fights
     * @param  array{id: int, rung: int, persona: int, set: string, target: int, rematch: bool, status: GameDuelStatus, matches: int, answered: int}  $lost
     */
    private static function rematchSet(SnapshotDuel $duel, DuelStepSettings $settings, array $fights, array $lost): ?string
    {
        $used = count(array_filter($fights, fn (array $fight): bool => $fight['rung'] === $lost['rung'] && $fight['rematch']));

        if ($used >= $settings->rematches) {
            return null;
        }

        $played = array_column(array_filter($fights, fn (array $fight): bool => $fight['persona'] === $lost['persona']), 'set');

        foreach ($duel->rematchSets as $key) {
            if (! in_array($key, $played, true) && $duel->set($key)?->persona($lost['persona']) !== null) {
                return $key;
            }
        }

        return null;
    }
}
