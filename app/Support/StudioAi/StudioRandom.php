<?php

namespace App\Support\StudioAi;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The chance Content Studio's generation draws on itself — how the samples
 * the library hands over become slots, the thread's mood, which Persona
 * writes what, when a comment comes, and every typing habit — in one place,
 * so a test can make it repeatable (seeded()) and the application draws from
 * a secure engine. Which samples the library hands over is its own uniform
 * draw (StudioSamplesQuery::pick()), outside a seed: a seeded test makes
 * that repeatable by what the library holds.
 */
final class StudioRandom
{
    private readonly Randomizer $randomizer;

    public function __construct(?Randomizer $randomizer = null)
    {
        $this->randomizer = $randomizer ?? new Randomizer;
    }

    /** The same draws every time for the same seed. */
    public static function seeded(int $seed): self
    {
        return new self(new Randomizer(new Mt19937($seed)));
    }

    /** A number in [0, 1). */
    public function float(): float
    {
        return $this->randomizer->nextFloat();
    }

    /** A whole number from $min to $max, both included. */
    public function int(int $min, int $max): int
    {
        return $max <= $min ? $min : $this->randomizer->getInt($min, $max);
    }

    /** Whether something that happens this share of the time happens now. */
    public function chance(float $share): bool
    {
        return $share > 0 && $this->float() < $share;
    }

    /**
     * One of the values, each as likely; none from none.
     *
     * @template T
     *
     * @param  list<T>  $values
     * @return T|null
     */
    public function pick(array $values): mixed
    {
        return $values === [] ? null : $values[$this->int(0, count($values) - 1)];
    }

    /**
     * The index of one of the weights, each as likely as its weight; none
     * when no weight is above zero.
     *
     * @param  list<float|int>  $weights
     */
    public function weightedIndex(array $weights): ?int
    {
        $total = array_sum(array_map(fn (float|int $weight): float => max(0.0, (float) $weight), $weights));

        if ($total <= 0) {
            return null;
        }

        $point = $this->float() * $total;

        foreach ($weights as $index => $weight) {
            $point -= max(0.0, (float) $weight);

            if ($point < 0) {
                return $index;
            }
        }

        // Rounding left the point at the very end: the last weighted one.
        for ($index = count($weights) - 1; $index >= 0; $index--) {
            if ($weights[$index] > 0) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The values in a new order.
     *
     * @template T
     *
     * @param  list<T>  $values
     * @return list<T>
     */
    public function shuffled(array $values): array
    {
        return $this->randomizer->shuffleArray($values);
    }
}
