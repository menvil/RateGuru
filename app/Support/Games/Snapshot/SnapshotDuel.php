<?php

namespace App\Support\Games\Snapshot;

/**
 * A version's Duel as published: the content sets it plays, and its ladder —
 * each rival a Persona, its name then, the set it plays, and its target: what
 * it matched on that set as the version froze it. A player who matches as
 * many or more beats it. The rematch sets come after.
 */
final readonly class SnapshotDuel
{
    /**
     * @param  array<string, SnapshotDuelSet>  $sets  by key
     * @param  list<array{persona: int, name: string, set: string, target: int}>  $rungs  in order, the boss last
     * @param  list<string>  $rematchSets  set keys
     */
    public function __construct(
        public array $sets,
        public array $rungs,
        public array $rematchSets,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $sets = [];

        foreach ((array) ($data['sets'] ?? []) as $set) {
            $read = SnapshotDuelSet::fromArray((array) $set);
            $sets[$read->key] = $read;
        }

        return new self(
            sets: $sets,
            rungs: array_values(array_map(fn (array $rung): array => [
                'persona' => (int) $rung['persona'],
                'name' => (string) ($rung['name'] ?? ''),
                'set' => (string) $rung['set'],
                'target' => (int) $rung['target'],
            ], (array) ($data['rungs'] ?? []))),
            rematchSets: array_values(array_map('strval', (array) ($data['rematch_sets'] ?? []))),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'sets' => array_values(array_map(fn (SnapshotDuelSet $set): array => $set->toArray(), $this->sets)),
            'rungs' => $this->rungs,
            'rematch_sets' => $this->rematchSets,
        ];
    }

    public function set(string $key): ?SnapshotDuelSet
    {
        return $this->sets[$key] ?? null;
    }
}
