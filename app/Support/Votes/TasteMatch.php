<?php

namespace App\Support\Votes;

/**
 * How often somebody's waiting votes agree with most voters
 * (docs/architecture/guest-votes.md): a vote agrees when nothing else on the
 * post, or in the question, has more votes than what it chose — a tie agrees.
 * Read from the counts as they are now, the voter's own vote not among them:
 * a vote where nobody else has voted yet has nothing to agree with, and is
 * left out of both numbers.
 */
final readonly class TasteMatch
{
    /** Below this many votes compared there is no match to tell yet. */
    public const FROM_VOTES = 3;

    /**
     * @param  int  $agreed  the votes compared that went with the most popular choice
     * @param  int  $votes  the votes compared: those where somebody else has voted too
     */
    public function __construct(
        public int $agreed,
        public int $votes,
    ) {}

    /**
     * @param  list<array{chosen: int|string, counts: array<int|string, int|float>}>  $votes  each vote's choice, and
     *                                                                                        the counts of every choice
     *                                                                                        there: a fraction where
     *                                                                                        votes of another scale are
     *                                                                                        shared
     */
    public static function of(array $votes): self
    {
        $agreed = 0;
        $compared = 0;

        foreach ($votes as $vote) {
            // Shares of votes are kept to a few places: a tie read from them still agrees, and a sum read from them
            // is nobody's vote below that.
            if ($vote['counts'] === [] || array_sum($vote['counts']) < 1e-9) {
                continue;
            }

            $compared++;
            $mine = (float) ($vote['counts'][$vote['chosen']] ?? 0);

            if ($mine >= max($vote['counts']) - 1e-9) {
                $agreed++;
            }
        }

        return new self($agreed, $compared);
    }

    public function known(): bool
    {
        return $this->votes >= self::FROM_VOTES;
    }

    public function percent(): int
    {
        return $this->votes === 0 ? 0 : (int) round($this->agreed * 100 / $this->votes);
    }

    /** How many more votes compared before the match is told: one where nobody else has voted brings it no nearer. */
    public function votesToGo(): int
    {
        return max(0, self::FROM_VOTES - $this->votes);
    }
}
