<?php

namespace App\Support\Games\Drafts;

use Random\Randomizer;

/**
 * Chooses A or B for Personas in a set's rounds, so a set holds strong and
 * weak rivals without an editor clicking every round: Personas added together
 * get strengths spread from none right to all right, and each Persona's
 * choices match the answer in exactly as many rounds as its strength says.
 * The editor still changes any choice by hand.
 *
 * A round is described by whether it scores and the option its answer is as
 * far as the draft decides it (VersusRoundCheck::$decided). A round with no
 * decided answer, or without points, gets a choice at random: it cannot make
 * a Persona stronger or weaker.
 */
final readonly class PersonaPicksFiller
{
    public function __construct(private Randomizer $random = new Randomizer) {}

    /**
     * Strengths for this many new Personas: spread evenly from 0 to the
     * rounds a choice can match — those that score and have an answer — in a
     * random order.
     *
     * @return list<int>
     */
    public function spreadTargets(int $count, int $decided): array
    {
        $scored = max(0, $decided);

        if ($count <= 0) {
            return [];
        }

        if ($count === 1) {
            return [$this->random->getInt(0, $scored)];
        }

        $targets = [];

        for ($index = 0; $index < $count; $index++) {
            $targets[] = (int) round($index * $scored / ($count - 1));
        }

        return $this->random->shuffleArray($targets);
    }

    /**
     * Choices that match the answer in exactly $target of the rounds that
     * score and have one — or in all of them, when there are fewer — and miss
     * it in the others. A round that cannot change the strength keeps the
     * choice it had, or gets one at random.
     *
     * @param  array<string, array{scored: bool, answer: int|null}>  $rounds  by round key
     * @param  array<string, int>  $kept  the choices made so far, by round key
     * @return array<string, int> the option chosen, by round key
     */
    public function picksFor(int $target, array $rounds, array $kept = []): array
    {
        $decided = array_keys(array_filter($rounds, fn (array $round): bool => $round['scored'] && $round['answer'] !== null));
        $right = array_flip(array_slice($this->random->shuffleArray($decided), 0, max(0, $target)));
        $picks = [];

        foreach ($rounds as $key => $round) {
            $picks[(string) $key] = match (true) {
                ! $round['scored'] || $round['answer'] === null => $kept[(string) $key] ?? $this->pick(),
                isset($right[$key]) => $round['answer'],
                default => 1 - $round['answer'],
            };
        }

        return $picks;
    }

    /** A choice at random: A or B. */
    public function pick(): int
    {
        return $this->random->getInt(0, 1);
    }

    /**
     * How many rounds the choices match: rounds that score and have an
     * answer, chosen as their answer is.
     *
     * @param  array<string, int>  $picks
     * @param  array<string, array{scored: bool, answer: int|null}>  $rounds  by round key
     */
    public static function matches(array $picks, array $rounds): int
    {
        $matches = 0;

        foreach ($rounds as $key => $round) {
            if ($round['scored'] && $round['answer'] !== null && ($picks[(string) $key] ?? null) === $round['answer']) {
                $matches++;
            }
        }

        return $matches;
    }
}
