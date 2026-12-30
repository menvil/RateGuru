<?php

namespace App\Support\Analytics\Funnels;

/**
 * The people of a funnel's step that starts a game, by the version of a game
 * each started there, and how far each of them got in it: how many of its
 * marks (GameScale) — as many as were recorded — and whether to the result.
 * Everyone is in one version, so together they are the people of the step.
 * As it is kept (toArray(), fromArray()). Pure.
 *
 * @phpstan-type Kept list<array{game: int, version: int, marks: array<int, int>, result: int}>
 */
final readonly class PlaysInside
{
    /** @param  Kept  $versions  those most people started first; of each, how many got to exactly so many of its marks and no further, and how many to the result */
    private function __construct(private array $versions) {}

    /** @param  Kept  $versions */
    public static function of(array $versions): self
    {
        $people = fn (array $version): int => array_sum($version['marks']) + $version['result'];
        // Of as many people the version published last, its number the highest.
        usort($versions, fn (array $one, array $other): int => [$people($other), $other['version']] <=> [$people($one), $one['version']]);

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
        return array_map(fn (array $version): array => ['game' => $version['game'], 'version' => $version['version'], 'people' => array_sum($version['marks']) + $version['result']], $this->versions);
    }

    public function people(): int
    {
        return array_sum(array_column($this->versions(), 'people'));
    }

    /**
     * How many who started a version got to each of its marks, and to its
     * result: whoever got further got there too.
     *
     * @return array{started: int, marks: array<int, int>, result: int}
     */
    public function reached(int $version, int $marks): array
    {
        $of = array_find($this->versions, fn (array $one): bool => $one['version'] === $version) ?? ['marks' => [], 'result' => 0];
        $further = fn (int $mark): int => $of['result'] + array_sum(array_filter($of['marks'], fn (int $reached): bool => $reached >= $mark, ARRAY_FILTER_USE_KEY));

        return [
            'started' => $further(0),
            'marks' => $marks < 1 ? [] : array_combine(range(1, $marks), array_map($further, range(1, $marks))),
            'result' => $of['result'],
        ];
    }
}
