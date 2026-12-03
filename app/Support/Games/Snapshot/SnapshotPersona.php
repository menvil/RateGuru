<?php

namespace App\Support\Games\Snapshot;

use App\Support\Games\Drafts\PersonaPicksFiller;

/**
 * A Persona's choices in a set's rounds as published: the option it chose,
 * by round key. What it matches is counted against the rounds' frozen answers.
 */
final readonly class SnapshotPersona
{
    /** @param  array<string, int>  $picks */
    public function __construct(
        public int $userId,
        public array $picks,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            userId: (int) $data['user_id'],
            picks: array_map('intval', (array) ($data['picks'] ?? [])),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['user_id' => $this->userId, 'picks' => $this->picks];
    }

    /**
     * How many of the rounds the choices match: the rounds that score and
     * have an answer, chosen as their answer is.
     *
     * @param  list<SnapshotRound>  $rounds
     */
    public function matches(array $rounds): int
    {
        $answers = [];

        foreach ($rounds as $round) {
            $answers[$round->key] = ['scored' => $round->scored, 'answer' => $round->answer];
        }

        return PersonaPicksFiller::matches($this->picks, $answers);
    }

    /**
     * @param  array<array-key, mixed>  $data  as a snapshot stores the list
     * @return list<self>
     */
    public static function listFromArray(array $data): array
    {
        return array_values(array_map(fn (mixed $persona): self => self::fromArray((array) $persona), $data));
    }
}
