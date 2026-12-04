<?php

namespace App\Support\Games\Flow;

use App\Enums\GameDuelGate;
use App\Enums\GameDuelGateMode;

/**
 * A Duel step's settings as the rules and screens read them. A step keeps
 * its settings as scalars, like every step: the ladder as
 * `persona:set,persona:set` (each rung a Persona's account and the content
 * set it plays), the rematch sets as `set,set`, and the save reminder's
 * screens and the share buttons as comma-separated names. Only reads.
 */
final readonly class DuelStepSettings
{
    /** The most rivals a ladder has. */
    public const MOST_RUNGS = 10;

    /** The most rematches a player is offered after a loss. */
    public const MOST_REMATCHES = 2;

    public const MOST_REMATCH_SETS = 10;

    /** The screens a guest may be reminded to save on. */
    public const SAVE_SCREENS = ['result', 'ladder', 'win', 'lose'];

    /** The share buttons a duel may show, in the order the row shows them. */
    public const SHARE_BUTTONS = ['share', 'link', 'x', 'facebook', 'whatsapp', 'telegram', 'email'];

    /**
     * @param  list<array{persona: int, set: int}>  $rungs  in order, the boss last
     * @param  list<int>  $rematchSets
     * @param  list<string>  $saveScreens
     * @param  list<string>  $shareButtons
     */
    private function __construct(
        public array $rungs,
        public int $rematches,
        public array $rematchSets,
        public GameDuelGate $gate,
        public GameDuelGateMode $gateMode,
        public array $saveScreens,
        public array $shareButtons,
    ) {}

    /** @param  array<string, mixed>  $settings  a Duel step's settings, normalised or not */
    public static function of(array $settings): self
    {
        return new self(
            rungs: self::rungs($settings['rungs'] ?? ''),
            rematches: is_numeric($settings['rematches'] ?? null) ? max(0, min(self::MOST_REMATCHES, (int) $settings['rematches'])) : 1,
            rematchSets: self::ids($settings['rematch_sets'] ?? ''),
            gate: GameDuelGate::tryFrom((string) ($settings['gate'] ?? '')) ?? GameDuelGate::BeforeBoss,
            gateMode: GameDuelGateMode::tryFrom((string) ($settings['gate_mode'] ?? '')) ?? GameDuelGateMode::PlayUnsaved,
            saveScreens: self::names($settings['save_screens'] ?? implode(',', self::SAVE_SCREENS), self::SAVE_SCREENS),
            shareButtons: self::names($settings['share_buttons'] ?? implode(',', self::SHARE_BUTTONS), self::SHARE_BUTTONS),
        );
    }

    /**
     * The ladder written as a step keeps it: `persona:set` pairs of positive
     * ids, in order, at most MOST_RUNGS of them; anything else is dropped.
     *
     * @return list<array{persona: int, set: int}>
     */
    public static function rungs(mixed $value): array
    {
        $rungs = [];

        foreach (explode(',', is_string($value) ? $value : '') as $pair) {
            if (preg_match('/\A\s*([1-9][0-9]{0,18}):([1-9][0-9]{0,18})\s*\z/', $pair, $match) === 1 && count($rungs) < self::MOST_RUNGS) {
                $rungs[] = ['persona' => (int) $match[1], 'set' => (int) $match[2]];
            }
        }

        return $rungs;
    }

    /** @param  list<array{persona: int, set: int}>  $rungs */
    public static function writeRungs(array $rungs): string
    {
        return implode(',', array_map(fn (array $rung): string => $rung['persona'].':'.$rung['set'], array_slice($rungs, 0, self::MOST_RUNGS)));
    }

    /**
     * Positive ids written as a step keeps them, each once, in order.
     *
     * @return list<int>
     */
    public static function ids(mixed $value, int $most = self::MOST_REMATCH_SETS): array
    {
        $ids = [];

        foreach (explode(',', is_string($value) ? $value : '') as $id) {
            $id = trim($id);

            if (preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 && ! in_array((int) $id, $ids, true) && count($ids) < $most) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * The names among those allowed, in the allowed order.
     *
     * @param  list<string>  $allowed
     * @return list<string>
     */
    public static function names(mixed $value, array $allowed): array
    {
        $given = array_map('trim', explode(',', is_string($value) ? strtolower($value) : ''));

        return array_values(array_filter($allowed, fn (string $name): bool => in_array($name, $given, true)));
    }

    /**
     * Whether the Duel asks a guest for an account on its own screens: at its
     * gate, or in the save block it shows them. The result's save block is
     * the result's own ask.
     */
    public function asksForAccount(): bool
    {
        return $this->rungs !== [] && ($this->gateAt() !== null || array_diff($this->saveScreens, ['result']) !== []);
    }

    /**
     * The rung a guest is asked for an account before, by its index: the
     * boss's, or the second rival's; none for a ladder too short for it, or
     * without a gate.
     */
    public function gateAt(?int $rungs = null): ?int
    {
        // A version reads its ladder from the snapshot: the count it froze.
        $count = $rungs ?? count($this->rungs);

        return match ($this->gate) {
            GameDuelGate::BeforeBoss => $count >= 2 ? $count - 1 : null,
            GameDuelGate::BeforeSecond => $count >= 2 ? 1 : null,
            GameDuelGate::Never => null,
        };
    }
}
