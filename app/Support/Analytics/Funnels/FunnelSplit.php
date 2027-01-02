<?php

namespace App\Support\Analytics\Funnels;

/**
 * Who the people of each step of a funnel are (FunnelPeopleQuery::split()):
 * by source, device, country and kind of page landed on, how many got to the
 * step, how many had an attempt whose time is over get there, and how many
 * stopped there — went no further, with no attempt that still has time. So
 * who got to a step are those who got to the next, those who stopped and
 * those who may still go on. Each count is kept by the step's place, from 0.
 * Pure.
 *
 * @phpstan-type Counts array{people: array<int, int>, settled: array<int, int>, stopped: array<int, int>}
 */
final readonly class FunnelSplit
{
    /** @var list<string> */
    public const array BY = ['source', 'device', 'country', 'landing'];

    /**
     * @param  Counts  $all
     * @param  array<string, array<string, Counts>>  $by  by BY, then by the value, FunnelCrowd::UNKNOWN of none
     */
    private function __construct(private array $all, private array $by) {}

    /**
     * @param  int  $steps  how many the funnel has
     * @param  iterable<array<string, mixed>>  $rows  the counts of each source, device, country and landing together
     */
    public static function of(int $steps, iterable $rows): self
    {
        $none = array_fill_keys(['people', 'settled', 'stopped'], array_fill(0, $steps, 0));
        $all = $none;
        $by = array_fill_keys(self::BY, []);

        foreach ($rows as $row) {
            $values = [
                'source' => $row['source_key'] ?? FunnelCrowd::UNKNOWN,
                'device' => $row['device'] ?? FunnelCrowd::UNKNOWN,
                'country' => $row['country'] ?? FunnelCrowd::UNKNOWN,
                'landing' => FunnelAudience::landingOf($row['landing_key'] ?? null),
            ];

            foreach (array_keys($none) as $figure) {
                for ($step = 0; $step < $steps; $step++) {
                    $count = (int) $row[$figure.'_'.($step + 1)];
                    $all[$figure][$step] += $count;

                    foreach ($values as $dimension => $value) {
                        $by[$dimension][(string) $value] ??= $none;
                        $by[$dimension][(string) $value][$figure][$step] += $count;
                    }
                }
            }
        }

        return new self($all, $by);
    }

    /** @param  array{all: Counts, by: array<string, array<string, Counts>>}  $kept */
    public static function fromArray(array $kept): self
    {
        return new self($kept['all'], $kept['by']);
    }

    /** @return array{all: Counts, by: array<string, array<string, Counts>>} */
    public function toArray(): array
    {
        return ['all' => $this->all, 'by' => $this->by];
    }

    /** How many a crowd is of, everyone in it. */
    public function count(int $step, bool $stopped): int
    {
        return $this->all[$stopped ? 'stopped' : 'people'][$step - 1];
    }

    /** How many who got to a step haven't gone on yet and still have time to: no crowd's. */
    public function stillHaveTime(int $step): int
    {
        return $this->all['people'][$step - 1] - ($this->all['people'][$step] ?? 0) - $this->all['stopped'][$step - 1];
    }

    /**
     * The share the figures give (FunnelFigures), of those whose time is over
     * alone: how many of them didn't go on from the step, of those who got to
     * it; or got to it, of those who entered. More didn't go on than stopped
     * there where some have come back since.
     *
     * @return array{over: int, of: int}
     */
    public function share(int $step, bool $stopped): array
    {
        return self::shareOf($this->all, $step, $stopped);
    }

    /**
     * How many of a crowd each value of a dimension is, the most first, with
     * the share of those of the value (share()).
     *
     * @param  string  $dimension  one of BY
     * @return array<string, array{count: int, over: int, of: int}>
     */
    public function by(string $dimension, int $step, bool $stopped): array
    {
        $rows = [];

        foreach ($this->by[$dimension] ?? [] as $value => $counts) {
            $count = $counts[$stopped ? 'stopped' : 'people'][$step - 1];

            if ($count > 0) {
                $rows[(string) $value] = ['count' => $count, ...self::shareOf($counts, $step, $stopped)];
            }
        }

        // As many of two: in the order of their values, the same each time.
        ksort($rows, SORT_STRING);
        uasort($rows, fn (array $one, array $other): int => $other['count'] <=> $one['count']);

        return $rows;
    }

    /**
     * @param  Counts  $counts
     * @return array{over: int, of: int}
     */
    private static function shareOf(array $counts, int $step, bool $stopped): array
    {
        return $stopped
            ? ['over' => $counts['settled'][$step - 1] - ($counts['settled'][$step] ?? 0), 'of' => $counts['settled'][$step - 1]]
            : ['over' => $counts['settled'][$step - 1], 'of' => $counts['settled'][0]];
    }
}
