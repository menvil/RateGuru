<?php

namespace App\Support\Analytics\Funnels;

/**
 * A funnel as counted over a period (FunnelQuery): the people of each step,
 * everyone once, by the attempt that got furthest; of those whose time is
 * over, the same — what a share is taken of, so people who may still get
 * there never make it look worse —; how many may still get to each; and the
 * median seconds from the step before to each, known only of steps in order.
 * Pure.
 *
 * @phpstan-type Kept array{people: non-empty-list<int>, settled: non-empty-list<int>, open: int, seconds: list<int|null>, waiting: list<int>}
 */
final readonly class FunnelFigures
{
    /**
     * @param  non-empty-list<int>  $people  by step
     * @param  non-empty-list<int>  $settled  by step, by the attempts whose time is over alone
     * @param  int  $open  the people not at the last step an attempt of whom still has time
     * @param  list<int|null>  $seconds  by step: none to the first
     * @param  list<int>  $waiting  by step, those of the open who haven't got to it: none before the first, all of them before the last
     */
    public function __construct(
        public array $people,
        public array $settled,
        public int $open = 0,
        public array $seconds = [],
        public array $waiting = [],
    ) {}

    /** @param  Kept  $kept */
    public static function fromArray(array $kept): self
    {
        return new self($kept['people'], $kept['settled'], $kept['open'], $kept['seconds'], $kept['waiting']);
    }

    /** @return Kept plain numbers alone, as any store keeps them */
    public function toArray(): array
    {
        return ['people' => $this->people, 'settled' => $this->settled, 'open' => $this->open, 'seconds' => $this->seconds, 'waiting' => $this->waiting];
    }

    /** How many got to the last step so far, those who may still get there not among them. */
    public function converted(): int
    {
        return $this->people[count($this->people) - 1];
    }

    /** The share of those who entered whose time is over that got to the last step; null below the fewest a share is shown of. */
    public function conversion(int $fewest = 1): ?float
    {
        return $this->reached(count($this->people) - 1, $fewest);
    }

    /** Whether people entered, and every one of them still has time: a share would say nothing yet. */
    public function isTooEarly(): bool
    {
        return $this->people[0] > 0 && $this->settled[0] === 0;
    }

    /** @param  int  $steps  how many the funnel has */
    public static function none(int $steps): self
    {
        $none = array_fill(0, max(1, $steps), 0);

        return new self($none, $none, waiting: $none);
    }

    /** The share of those who entered whose time is over that got to the step; null below the fewest a share is shown of. */
    public function reached(int $step, int $fewest = 1): ?float
    {
        return self::share($this->settled[$step] ?? 0, $this->settled[0], $fewest);
    }

    /** The same, of those of the step before it. */
    public function kept(int $step, int $fewest = 1): ?float
    {
        return $step === 0 ? null : self::share($this->settled[$step] ?? 0, $this->settled[$step - 1] ?? 0, $fewest);
    }

    /** The step most are lost before, by the share of those of the step before it; null when no share can be told, or nobody is lost anywhere. */
    public function worst(int $fewest = 1): ?int
    {
        $worst = null;

        foreach (array_keys($this->settled) as $step) {
            $kept = $this->kept($step, $fewest);

            if ($kept !== null && $kept < 1.0 && ($worst === null || $kept < $this->kept($worst, $fewest))) {
                $worst = $step;
            }
        }

        return $worst;
    }

    /** These and those of other people together; how long a step takes is not known of both. */
    public function plus(self $others): self
    {
        return $this->with($others, 1);
    }

    /** What is left of these once those of some of the people are taken out of them. */
    public function less(self $some): self
    {
        return $this->with($some, -1);
    }

    private function with(self $others, int $times): self
    {
        $each = fn (array $these, array $those): array => array_map(fn (int $one, int $other): int => max(0, $one + $times * $other), $these, $those);
        /** @var non-empty-list<int> $people */
        $people = $each($this->people, $others->people);
        /** @var non-empty-list<int> $settled */
        $settled = $each($this->settled, $others->settled);

        return new self($people, $settled, max(0, $this->open + $times * $others->open), [], $each($this->waiting, $others->waiting));
    }

    private static function share(int $of, int $all, int $fewest): ?float
    {
        return $all < max(1, $fewest) ? null : $of / $all;
    }
}
