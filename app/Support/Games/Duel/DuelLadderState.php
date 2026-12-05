<?php

namespace App\Support\Games\Duel;

use App\Enums\GameDuelGateMode;
use App\Enums\GameDuelPhase;
use App\Enums\GameDuelStatus;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Support\Games\Flow\DuelStepSettings;
use App\Support\Games\Play\GameVisitor;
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
     * @param  int  $rematchesLeft  after a loss, the rematches the rival can still be played: its allowance left, as far as rematch sets it answered remain
     */
    private function __construct(
        public GameDuelPhase $phase,
        public ?DuelFight $current,
        public ?int $next,
        public ?string $rematch,
        public bool $gated,
        public int $rungs,
        public int $rematchesLeft = 0,
    ) {}

    /**
     * Where an attempt stands, from its fights as stored. A player is never
     * gated who is signed in, or whose attempt went to an account.
     *
     * @param  iterable<GameDuel>  $fights  the attempt's fights, in the order they began
     */
    public static function ofAttempt(SnapshotDuel $duel, DuelStepSettings $settings, iterable $fights, GameAttempt $attempt, GameVisitor $visitor): self
    {
        $read = [];

        foreach ($fights as $fight) {
            $read[] = $fight->fight();
        }

        return self::of($duel, $settings, $read, self::hasAccount($attempt, $visitor));
    }

    /** Whether the player has an account: signed in, or the attempt is an account's. */
    public static function hasAccount(GameAttempt $attempt, GameVisitor $visitor): bool
    {
        return $visitor->userId !== null || $attempt->user_id !== null;
    }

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

        $sets = self::rematchSets($duel, $settings, $fights, $last);

        return new self(GameDuelPhase::Lost, $last, null, $sets[0] ?? null, false, $rungs, count($sets));
    }

    /**
     * The fight a request would start from here: after a loss, a rematch
     * with the same rival on the next rematch set, its target what the rival
     * matches there; otherwise the next rival up the ladder with its frozen
     * target. None when the request has nothing to start.
     *
     * @return array{rung: int, persona: int, set: string, target: int}|null
     */
    public function nextFight(SnapshotDuel $duel, bool $rematch): ?array
    {
        if ($rematch) {
            return $this->phase === GameDuelPhase::Lost && $this->rematch !== null && $this->current !== null
                ? ['rung' => $this->current->rung, 'persona' => $this->current->persona, 'set' => $this->rematch, 'target' => $duel->set($this->rematch)?->matchesOf($this->current->persona) ?? 0]
                : null;
        }

        if ($this->next === null || ! isset($duel->rungs[$this->next])) {
            return null;
        }

        $rival = $duel->rungs[$this->next];

        return ['rung' => $this->next, 'persona' => $rival['persona'], 'set' => $rival['set'], 'target' => $rival['target']];
    }

    /** Whether a fight ended with this many matches is the player's: a tie counts for them. */
    public static function wins(int $matches, int $target): bool
    {
        return $matches >= $target;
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
     * The sets the rematches still left after this loss can be played on, in
     * order: rematch sets the rival answered that this attempt hasn't fought
     * it on, as many as the rival's rematches left — none once they are
     * spent. The first is the next rematch's.
     *
     * @param  list<DuelFight>  $fights
     * @return list<string>
     */
    private static function rematchSets(SnapshotDuel $duel, DuelStepSettings $settings, array $fights, DuelFight $lost): array
    {
        $used = count(array_filter($fights, fn (DuelFight $fight): bool => $fight->rung === $lost->rung && $fight->rematch));
        $left = $settings->rematches - $used;

        if ($left <= 0) {
            return [];
        }

        $played = array_map(fn (DuelFight $fight): string => $fight->set, array_filter($fights, fn (DuelFight $fight): bool => $fight->persona === $lost->persona));
        $sets = array_values(array_filter($duel->rematchSets, fn (string $key): bool => ! in_array($key, $played, true) && $duel->set($key)?->persona($lost->persona) !== null));

        return array_slice($sets, 0, $left);
    }
}
