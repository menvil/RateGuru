<?php

namespace App\Support\Analytics\Funnels;

/**
 * A funnel as counted over a period (FunnelQuery): the people of each step,
 * everyone once, by the attempt that got furthest; of those whose time is
 * over, the same — what a share is taken of, so people who may still get
 * there never make it look worse —; how many may still get there; and the
 * median seconds from the step before to each, known only of steps in order.
 * Pure.
 */
final readonly class FunnelFigures
{
    /**
     * @param  non-empty-list<int>  $people  by step
     * @param  non-empty-list<int>  $settled  by step, by the attempts whose time is over alone
     * @param  int  $open  the people not at the last step an attempt of whom still has time
     * @param  list<int|null>  $seconds  by step: none to the first
     */
    public function __construct(
        public array $people,
        public array $settled,
        public int $open = 0,
        public array $seconds = [],
    ) {}

    /** @param  int  $steps  how many the funnel has */
    public static function none(int $steps): self
    {
        $none = array_fill(0, max(1, $steps), 0);

        return new self($none, $none);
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

    /** The step most are lost before, by the share of those of the step before it; null when no share can be told. */
    public function worst(int $fewest = 1): ?int
    {
        $worst = null;

        foreach (array_keys($this->settled) as $step) {
            $kept = $this->kept($step, $fewest);

            if ($kept !== null && ($worst === null || $kept < $this->kept($worst, $fewest))) {
                $worst = $step;
            }
        }

        return $worst;
    }

    private static function share(int $of, int $all, int $fewest): ?float
    {
        return $all < max(1, $fewest) ? null : $of / $all;
    }
}
