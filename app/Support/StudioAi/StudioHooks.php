<?php

namespace App\Support\StudioAi;

/**
 * The details of her that a thread's slots are hooked on, in turn: each of the
 * things the analysis says a visitor notices first is used once, in a
 * random order, before any is used again.
 */
final class StudioHooks
{
    /** @var list<string> */
    private array $left = [];

    /** @param  list<string>  $details */
    public function __construct(
        private readonly array $details,
        private readonly StudioRandom $random,
    ) {}

    /** The next detail; none when the analysis noticed none. */
    public function next(): ?string
    {
        if ($this->details === []) {
            return null;
        }

        if ($this->left === []) {
            $this->left = $this->random->shuffled($this->details);
        }

        return array_shift($this->left);
    }
}
