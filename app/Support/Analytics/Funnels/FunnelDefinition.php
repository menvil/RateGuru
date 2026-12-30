<?php

namespace App\Support\Analytics\Funnels;

use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\FunnelWindow;
use App\Exceptions\Analytics\InvalidFunnelException;

/**
 * A funnel: its two to six steps, whether they count one after another, how
 * long a person has for all of them, and who enters. A question about what
 * the site already keeps, so one just made reads the past as well. As it is
 * saved (toArray(), fromArray()). Pure.
 */
final readonly class FunnelDefinition
{
    public const int FEWEST_STEPS = 2;

    public const int MOST_STEPS = 6;

    /**
     * @param  non-empty-list<FunnelStep>  $steps
     *
     * @throws InvalidFunnelException
     */
    public function __construct(
        public array $steps,
        public FunnelOrder $order = FunnelOrder::InOrder,
        public FunnelWindow $window = FunnelWindow::Week,
        public FunnelAudience $audience = new FunnelAudience,
    ) {
        if (count($steps) < self::FEWEST_STEPS || count($steps) > self::MOST_STEPS) {
            throw new InvalidFunnelException('A funnel has '.self::FEWEST_STEPS.' to '.self::MOST_STEPS.' steps.');
        }

        // An attempt begins at one moment: when a person did it for the third time is told by a step after another.
        if ($steps[0]->times() > 1) {
            throw new InvalidFunnelException('Count posts from the second step on: the first one begins at one vote.', 0);
        }

        $days = 0;

        foreach ($steps as $at => $step) {
            if ($step->type !== FunnelStepType::CameBack) {
                continue;
            }

            if ($at === 0 || $order === FunnelOrder::AnyOrder) {
                throw new InvalidFunnelException('Coming back is counted from the step before it: put it after one, in a funnel whose steps are in order.', $at);
            }

            if ($window === FunnelWindow::Visit) {
                throw new InvalidFunnelException('Nobody comes back on another day within one visit: give the funnel more time.', $at);
            }

            // Each return is so many days after the step before it, all of them within the funnel's time.
            if (($days += $step->returnDays()[0] ?? 1) > (int) $window->days()) {
                throw new InvalidFunnelException('That day is past the time the funnel gives: give it more, or let them come back sooner.', $at);
            }
        }

        if ($order === FunnelOrder::AnyOrder && count(array_unique(array_map(fn (FunnelStep $step): string => (string) json_encode($step->toArray()), $steps))) < count($steps)) {
            throw new InvalidFunnelException('In any order the same step twice is one step: change one of them, or count the steps in order.');
        }
    }

    /**
     * A funnel as it was saved.
     *
     * @param  array<array-key, mixed>  $saved
     *
     * @throws InvalidFunnelException
     */
    public static function fromArray(array $saved): self
    {
        $steps = [];

        foreach (is_array($saved['steps'] ?? null) ? array_values($saved['steps']) : [] as $at => $step) {
            try {
                $steps[] = FunnelStep::fromArray(is_array($step) ? $step : []);
            } catch (InvalidFunnelException $invalid) {
                throw new InvalidFunnelException($invalid->getMessage(), $at);
            }
        }

        if ($steps === []) {
            throw new InvalidFunnelException('A funnel has '.self::FEWEST_STEPS.' to '.self::MOST_STEPS.' steps.');
        }

        $audience = $saved['audience'] ?? [];

        return new self(
            $steps,
            (is_string($saved['order'] ?? null) ? FunnelOrder::tryFrom($saved['order']) : null) ?? throw new InvalidFunnelException('Say whether the steps are in order.'),
            (is_string($saved['window'] ?? null) ? FunnelWindow::tryFrom($saved['window']) : null) ?? throw new InvalidFunnelException('Say how long a person has.'),
            is_array($audience) ? FunnelAudience::fromArray($audience) : throw new InvalidFunnelException('Who enters is narrowed to something it can’t be.'),
        );
    }

    /** The same funnel of paid or unpaid traffic alone, or of both, whichever its own is of. */
    public function withTraffic(?string $traffic): self
    {
        return new self($this->steps, $this->order, $this->window, $this->audience->withTraffic($traffic));
    }

    /** The same funnel, of those of the people who are among the others too; null when nobody it lets in can be. */
    public function among(FunnelAudience $others): ?self
    {
        $both = $this->audience->within($others);

        return $both === null ? null : new self($this->steps, $this->order, $this->window, $both);
    }

    /** The same funnel as far as one of its steps, itself when it has no more. */
    public function upTo(int $steps): self
    {
        return $steps >= count($this->steps) ? $this : new self(array_slice($this->steps, 0, max(1, $steps)), $this->order, $this->window, $this->audience);
    }

    /** @return array{steps: list<array<string, int|string|bool>>, order: string, window: string, audience: array<string, int|string|bool>} */
    public function toArray(): array
    {
        return [
            'steps' => array_map(fn (FunnelStep $step): array => $step->toArray(), $this->steps),
            'order' => $this->order->value,
            'window' => $this->window->value,
            'audience' => $this->audience->toArray(),
        ];
    }
}
