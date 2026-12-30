<?php

namespace App\Support\Analytics\Funnels;

/**
 * The people of a funnel's step that starts a game, by the version of a game
 * each started there: how many got to each of its marks (GameScale) — as many
 * as were recorded — and to its result, each counted by what was recorded of
 * it alone. Everyone is in one version, so together they are the people of
 * the step. As it is kept (toArray(), fromArray()). Pure.
 *
 * @phpstan-type Kept list<array{game: int, version: int, people: int, marks: array<int, int>, result: int}>
 */
final readonly class PlaysInside
{
    /** @param  Kept  $versions  those most people started first; of each, how many started it, got to each of its marks and to the result */
    private function __construct(private array $versions) {}

    /** @param  Kept  $versions */
    public static function of(array $versions): self
    {
        // Of as many people the version published last, its number the highest.
        usort($versions, fn (array $one, array $other): int => [$other['people'], $other['version']] <=> [$one['people'], $one['version']]);

        return new self($versions);
    }

    /** @return Kept */
    public function toArray(): array
    {
        return $this->versions;
    }

    /** @param  Kept  $kept */
    public static function fromArray(array $kept): self
    {
        return self::of($kept);
    }

    /** @return list<array{game: int, version: int, people: int}> the versions they started, those most of them did first */
    public function versions(): array
    {
        return array_map(fn (array $version): array => ['game' => $version['game'], 'version' => $version['version'], 'people' => $version['people']], $this->versions);
    }

    public function people(): int
    {
        return array_sum(array_column($this->versions, 'people'));
    }

    /**
     * How many who started a version got to each of its marks, and to its result.
     *
     * @return array{started: int, marks: array<int, int>, result: int}
     */
    public function reached(int $version, int $marks): array
    {
        $of = array_find($this->versions, fn (array $one): bool => $one['version'] === $version) ?? ['people' => 0, 'marks' => [], 'result' => 0];

        return [
            'started' => $of['people'],
            'marks' => $marks < 1 ? [] : array_map(fn (int $mark): int => $of['marks'][$mark] ?? 0, array_combine(range(1, $marks), range(1, $marks))),
            'result' => $of['result'],
        ];
    }
}
