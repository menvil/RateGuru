<?php

namespace App\Support\StudioAi;

use LogicException;

/**
 * The time the post's job counts its budgets on — its own, and the frames'
 * of a clip (AnalyzeStudioPlanImageJob, StudioAnalysisFrameReader) — in
 * seconds from an arbitrary start. Monotonic (hrtime), so a wall clock set
 * back or forward never stretches or shrinks a budget; one clock for both,
 * so they count the same seconds. A test makes it stand still and moves it
 * by hand (stopped(), advance()).
 */
final class StudioClock
{
    private function __construct(private ?float $stoppedAt) {}

    /** The host's monotonic clock. */
    public static function running(): self
    {
        return new self(null);
    }

    /** A clock that stands at $at until it is moved. */
    public static function stopped(float $at = 0.0): self
    {
        return new self($at);
    }

    public function seconds(): float
    {
        return $this->stoppedAt ?? hrtime(true) / 1e9;
    }

    /**
     * Moves a stopped clock on.
     *
     * @throws LogicException for the host's clock, which moves by itself
     */
    public function advance(float $seconds): void
    {
        if ($this->stoppedAt === null) {
            throw new LogicException('Only a stopped clock is moved by hand.');
        }

        $this->stoppedAt += max(0.0, $seconds);
    }
}
