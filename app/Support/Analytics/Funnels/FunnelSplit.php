<?php

namespace App\Support\Analytics\Funnels;

/**
 * Who the people of each step of a funnel are (FunnelPeopleQuery::split()):
 * by source, device, country and kind of page landed on, how many got to the
 * step, how many of them have had all the time the funnel gives, and how many
 * of those went no further. Pure.
 *
 * @phpstan-type Counts array{people: list<int>, settled: list<int>, stopped: list<int>}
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

    /**
     * How many of a crowd each value of a dimension is, the most first, and
     * of how many: those who got to the step and have had their time, of who
     * stopped there; of who got to it, everyone who entered.
     *
     * @param  string  $dimension  one of BY
     * @return array<string, array{count: int, of: int}>
     */
    public function by(string $dimension, int $step, bool $stopped): array
    {
        $rows = [];

        foreach ($this->by[$dimension] ?? [] as $value => $counts) {
            $count = $counts[$stopped ? 'stopped' : 'people'][$step - 1];

            if ($count > 0) {
                $rows[(string) $value] = ['count' => $count, 'of' => $stopped ? $counts['settled'][$step - 1] : $counts['people'][0]];
            }
        }

        uasort($rows, fn (array $one, array $other): int => $other['count'] <=> $one['count']);

        return $rows;
    }
}
