<?php

namespace App\Support\Games\Flow;

use App\Contracts\Games\FlowGoal;
use App\Enums\FunnelStepType;
use App\Enums\GameMilestone;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\Funnel;
use App\Support\Analytics\Funnels\FunnelDefinition;
use App\Support\Analytics\Funnels\FunnelStep;

/**
 * A goal of Analytics → Funnels as the goal of a flow, asked of the players of
 * the flow's game from their start of it (FunnelDefinition::fromGame()). A
 * version keeps it in its snapshot as it was published — the name and what it
 * counts — so a goal changed later changes no version. One that can't be
 * asked of the game says why (problem) and is reached by nobody.
 */
final readonly class ListedGoal implements FlowGoal
{
    /** What tells one from the goals a game counts itself, where a goal is one word. */
    private const string PREFIX = 'funnel:';

    private function __construct(public int $id, public string $name, public ?FunnelDefinition $asks, public ?string $problem = null) {}

    public static function of(Funnel $goal, int $gameId): self
    {
        try {
            $asks = $goal->counts()->fromGame($gameId);
        } catch (InvalidFunnelException $invalid) {
            return new self($goal->id, $goal->name, null, $invalid->getMessage());
        }

        return array_any($asks->steps, fn (FunnelStep $step): bool => $step->type === FunnelStepType::GameGoal)
            ? new self($goal->id, $goal->name, null, 'It asks for the goal of a game itself.')
            : new self($goal->id, $goal->name, $asks);
    }

    /** The word the goal of this ID is chosen by (key()). */
    public static function keyOf(int $id): string
    {
        return self::PREFIX.$id;
    }

    /** The ID in the word a goal is chosen by; null for any other. */
    public static function idIn(?string $key): ?int
    {
        $id = str_starts_with((string) $key, self::PREFIX) ? substr((string) $key, strlen(self::PREFIX)) : '';

        return ctype_digit($id) && strlen($id) <= 18 ? (int) $id : null;
    }

    /** @param  array<array-key, mixed>  $frozen  as toArray() */
    public static function fromArray(array $frozen): self
    {
        [$id, $name] = [(int) ($frozen['id'] ?? 0), (string) ($frozen['name'] ?? '')];

        try {
            return new self($id, $name, FunnelDefinition::fromArray((array) ($frozen['asks'] ?? [])));
        } catch (InvalidFunnelException $invalid) {
            // Of a step taken off since: the version plays on, and nobody reaches its goal any more.
            return new self($id, $name, null, $invalid->getMessage());
        }
    }

    /** @return array{id: int, name: string, asks: array<string, mixed>|null} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'asks' => $this->asks?->toArray()];
    }

    public function key(): string
    {
        return self::keyOf($this->id);
    }

    public function label(): string
    {
        return $this->name;
    }

    public function counts(): string
    {
        return 'Counts when whoever started the game goes on to do all its steps, in their order and within its time. It is found in the recorded visits a minute or two after that, and counts for the last game they started before it.';
    }

    public function icon(): string
    {
        return 'target';
    }

    /** The game it is asked of; none of one that can't be. */
    public function gameId(): ?int
    {
        return ($this->asks->steps[0] ?? null)?->numberOf('game');
    }

    /**
     * What it asks of the play itself, on the screens of the flow.
     *
     * @return list<FunnelStep>
     */
    public function inTheGame(): array
    {
        $steps = $this->asks->steps ?? [];
        $game = $this->gameId();

        return array_values(array_filter(array_slice($steps, 1), fn (FunnelStep $step): bool => $step->type->isGames() && $step->numberOf('game') === $game));
    }

    public function milestone(): ?GameMilestone
    {
        return null;
    }

    public function step(): ?string
    {
        return null;
    }

    public function is(FlowGoal $other): bool
    {
        return $other instanceof self && $other->id === $this->id && $other->asks?->toArray() === $this->asks?->toArray();
    }
}
