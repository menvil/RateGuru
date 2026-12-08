<?php

namespace App\Support\Games\Snapshot;

use App\Enums\GameRoundMode;
use App\Support\Games\Results\ResultProfileCoverage;
use App\Support\Games\Results\ResultProfileRange;

/**
 * A content set a Duel plays, as published: its scoring, its rounds with the
 * crowd's votes and answers as they stood, its result profiles — the title a
 * player wins on it — and the Personas' choices in its rounds. Keyed `c{id}`.
 */
final readonly class SnapshotDuelSet
{
    /**
     * @param  list<SnapshotRound>  $rounds
     * @param  list<SnapshotProfile>  $profiles
     * @param  list<SnapshotPersona>  $personas
     */
    public function __construct(
        public string $key,
        public string $name,
        public int $pointsPerRound,
        public int $crowdMinVotes,
        public int $crowdMinGap,
        public array $rounds,
        public array $profiles,
        public array $personas,
    ) {}

    public static function keyOf(int $setId): string
    {
        return 'c'.$setId;
    }

    /** The content set a key names: keyOf() read back. */
    public static function idOf(string $key): int
    {
        return (int) substr($key, 1);
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $scoring = (array) ($data['scoring'] ?? []);

        return new self(
            key: (string) $data['key'],
            name: (string) ($data['name'] ?? ''),
            pointsPerRound: (int) ($scoring['points_per_round'] ?? 1),
            crowdMinVotes: (int) ($scoring['crowd_min_votes'] ?? 0),
            crowdMinGap: (int) ($scoring['crowd_min_gap'] ?? 0),
            rounds: array_values(array_map(fn (array $round): SnapshotRound => SnapshotRound::fromArray($round), (array) ($data['rounds'] ?? []))),
            profiles: array_values(array_map(fn (array $profile): SnapshotProfile => SnapshotProfile::fromArray($profile), (array) ($data['profiles'] ?? []))),
            personas: SnapshotPersona::listFromArray((array) ($data['personas'] ?? [])),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'scoring' => ['points_per_round' => $this->pointsPerRound, 'crowd_min_votes' => $this->crowdMinVotes, 'crowd_min_gap' => $this->crowdMinGap],
            'rounds' => array_map(fn (SnapshotRound $round): array => $round->toArray(), $this->rounds),
            'profiles' => array_map(fn (SnapshotProfile $profile): array => $profile->toArray(), $this->profiles),
            'personas' => array_map(fn (SnapshotPersona $persona): array => $persona->toArray(), $this->personas),
        ];
    }

    public function persona(int $userId): ?SnapshotPersona
    {
        foreach ($this->personas as $persona) {
            if ($persona->userId === $userId) {
                return $persona;
            }
        }

        return null;
    }

    /** What a Persona matches on this set, or null when it has no choices here. */
    public function matchesOf(int $userId): ?int
    {
        return $this->persona($userId)?->matches($this->rounds);
    }

    public function profile(string $key): ?SnapshotProfile
    {
        return SnapshotProfile::find($this->profiles, $key);
    }

    /** The rounds a player's matches on the set are counted out of. */
    public function scoredRoundCount(): int
    {
        return count(array_filter($this->rounds, fn (SnapshotRound $round): bool => $round->scored));
    }

    /** Whether every round that scores on the set is matched against the crowd. */
    public function scoresByCrowdOnly(): bool
    {
        foreach ($this->rounds as $round) {
            if ($round->scored && $round->mode !== GameRoundMode::Crowd) {
                return false;
            }
        }

        return true;
    }

    /** The title a player with this many matches wins on the set. */
    public function profileFor(int $matches): ?SnapshotProfile
    {
        $index = ResultProfileCoverage::profileFor(
            array_map(fn (SnapshotProfile $profile): ResultProfileRange => new ResultProfileRange($profile->name->english(), $profile->min, $profile->max), $this->profiles),
            $matches,
        );

        return $index === null ? null : $this->profiles[$index];
    }
}
