<?php

namespace App\Support\Rating;

use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;

/**
 * The line a question's answers lie on, and how a vote cast in one of its
 * scales reads in another (docs/rating/configurable-voting.md, "Regional
 * scales").
 *
 * The question's own answers, in their order, are the stretches 0–1, 1–2, …
 * up to their count. A regional option lies over the stretch it was given
 * (RatingOption::$range_from to $range_to). A vote is shared between the
 * options of another scale by how much of its stretch each covers: a vote
 * for 4.70–6.20 is 20% the fifth answer (4–5), 67% the sixth and 13% the
 * seventh. In its own scale it is that one answer, whole. Nothing of this is
 * stored: a vote keeps the option pressed, and every view is read from the
 * votes when it is drawn.
 */
final readonly class RatingScaleLine
{
    /** The least share of a vote an option gets for the vote to read as that option ("≈ D or E"). */
    public const float READING_SHARE = 0.2;

    /**
     * How far a share may fall short of READING_SHARE and still reach it: the bounds are kept to four places, so
     * Europe's fifth of six, 6.6667–8.3333, gives the seventh of ten 0.19999 where a fifth is meant.
     */
    public const float SHARE_TOLERANCE = 0.001;

    /** Overlaps and shares this close to a bound are on it: the bounds are kept to four places. */
    private const float EPSILON = 1e-9;

    /**
     * @param  array<int, array{0: float, 1: float}>  $segments  option id => its stretch [from, to]
     * @param  int  $length  how many of the question's own answers the line spans
     */
    private function __construct(private array $segments, public int $length) {}

    /**
     * @param  iterable<RatingOption>  $own  the question's own answers; only those taking votes have a place on the line, in their order
     * @param  iterable<RatingOption>  $regional  its scales' options, archived ones and those of a scale turned off too
     */
    public static function of(iterable $own, iterable $regional = []): self
    {
        $current = collect($own)
            ->filter(fn (RatingOption $option): bool => $option->isCurrent())
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();
        $segments = [];

        foreach ($current as $index => $option) {
            $segments[(int) $option->id] = [(float) $index, (float) ($index + 1)];
        }

        foreach ($regional as $option) {
            if ($option->range_from !== null && $option->range_to !== null) {
                $segments[(int) $option->id] = [(float) $option->range_from, (float) $option->range_to];
            }
        }

        return new self($segments, $current->count());
    }

    /**
     * The question's line: its own answers as loaded, or read, and every option of its scales.
     *
     * @param  iterable<RatingOption>|null  $own  the question's own answers when the caller has read them already
     */
    public static function forGroup(RatingGroup $group, ?iterable $own = null): self
    {
        $own ??= $group->relationLoaded('options') ? $group->options : $group->options()->get();
        $regional = $group->relationLoaded('scales')
            ? $group->scales->flatMap(fn (RatingScale $scale) => $scale->options)
            : RatingOption::query()->where('rating_group_id', $group->id)->whereNotNull('rating_scale_id')->get();

        return self::of($own, $regional);
    }

    /**
     * The options of the scale an option is an answer of, left to right: its regional scale's current ones, or
     * the question's own. What a vote for it is read against, as the one who cast it saw it — an option no longer
     * taking votes as the one of them it overlaps most (mainReading()). The question's scales and their options as
     * loaded.
     *
     * @return list<int>
     */
    public static function viewOf(RatingGroup $group, int $optionId): array
    {
        $scale = $group->scales->first(fn (RatingScale $scale): bool => $scale->options->contains('id', $optionId));

        return array_values($scale !== null
            ? $scale->currentOptions()->modelKeys()
            : $group->options->filter(fn (RatingOption $option): bool => $option->isCurrent())->sortBy([['sort_order', 'asc'], ['id', 'asc']])->modelKeys());
    }

    /**
     * The option of a view a vote for $source reads as most: itself where it is one of them, else the one getting
     * the largest share of it, the first of equal ones; null for a vote with no place on the line.
     *
     * @param  list<int>  $view
     */
    public function mainReading(int $source, array $view): ?int
    {
        $shares = array_filter($this->shares($source, $view), fn (float $share): bool => $share > 0.0);

        if ($shares === []) {
            return null;
        }

        $highest = max($shares);

        return (int) array_key_first(array_filter($shares, fn (float $share): bool => $share >= $highest - self::EPSILON));
    }

    /** @return array{0: float, 1: float}|null the option's stretch; null for one with no place on the line (an archived own answer) */
    public function segment(int $optionId): ?array
    {
        return $this->segments[$optionId] ?? null;
    }

    /**
     * How a vote for $source is shared between the options of a view: whole to itself when it is one of them,
     * else by how much of its stretch each covers. All zero for a vote with no place on the line.
     *
     * @param  list<int>  $view  the options of the scale it is read in
     * @return array<int, float> option id => share of the one vote, in the view's order
     */
    public function shares(int $source, array $view): array
    {
        $shares = array_fill_keys($view, 0.0);

        if (array_key_exists($source, $shares)) {
            $shares[$source] = 1.0;

            return $shares;
        }

        $segment = $this->segments[$source] ?? null;

        if ($segment === null) {
            return $shares;
        }

        [$from, $to] = $segment;

        foreach ($view as $target) {
            $stretch = $this->segments[$target] ?? null;

            if ($stretch === null) {
                continue;
            }

            $overlap = min($to, $stretch[1]) - max($from, $stretch[0]);

            if ($overlap > self::EPSILON) {
                $shares[$target] = $overlap / ($to - $from);
            }
        }

        return $shares;
    }

    /**
     * The options of a view a vote for $source reads as: those getting at least READING_SHARE of it, or, for a
     * vote wider than that over a fine scale, every option it covers. Empty for a vote with no place on the line.
     *
     * @param  list<int>  $view
     * @return list<int>
     */
    public function reading(int $source, array $view): array
    {
        $shares = array_filter($this->shares($source, $view), fn (float $share): bool => $share > 0.0);
        $read = array_keys(array_filter($shares, fn (float $share): bool => $share >= self::READING_SHARE - self::SHARE_TOLERANCE));

        return $read !== [] ? $read : array_keys($shares);
    }

    /**
     * Votes, counted by the option pressed, read in a view.
     *
     * - `exact`: the shares added up, a fraction where votes cast in another scale are shared;
     * - `count`: a whole number, by the largest remainder, so that a view's counts add up to the votes it reads;
     * - `percent`: `exact` out of every vote counted, to a tenth.
     *
     * Every vote counts toward the whole, one with no place on the line too (an archived own answer's), as a
     * question's results always have.
     *
     * @param  array<int, int>  $counts  option id => votes for it
     * @param  list<int>  $view
     * @return array<int, array{exact: float, count: int, percent: float}> in the view's order
     */
    public function results(array $counts, array $view): array
    {
        $exact = array_fill_keys($view, 0.0);

        foreach ($counts as $source => $votes) {
            if ($votes <= 0) {
                continue;
            }

            foreach ($this->shares((int) $source, $view) as $target => $share) {
                $exact[$target] += $votes * $share;
            }
        }

        $total = array_sum($counts);
        $whole = self::wholeNumbers($exact);
        $results = [];

        foreach ($exact as $option => $value) {
            $results[$option] = [
                'exact' => $value,
                'count' => $whole[$option],
                'percent' => $total > 0 ? round(($value / $total) * 100, 1) : 0.0,
            ];
        }

        return $results;
    }

    /**
     * Fractions made whole numbers that add up to their sum, rounded: each rounded down, then the units left
     * given to the largest remainders, the first of equal ones first.
     *
     * @param  array<int, float>  $exact
     * @return array<int, int>
     */
    public static function wholeNumbers(array $exact): array
    {
        $whole = [];
        $remainders = [];

        foreach ($exact as $key => $value) {
            $whole[$key] = (int) floor($value + self::EPSILON);
            // Rounded past the bounds' four places: two remainders that are the same apart from floating noise
            // tie, and the first of them is given the unit.
            $remainders[$key] = round($value - $whole[$key], 9);
        }

        $left = (int) round(array_sum($exact)) - array_sum($whole);

        if ($left > 0) {
            $order = array_keys($remainders);
            $position = array_flip($order);
            usort($order, fn (int $a, int $b): int => [$remainders[$b], $position[$a]] <=> [$remainders[$a], $position[$b]]);

            foreach (array_slice($order, 0, $left) as $key) {
                $whole[$key]++;
            }
        }

        return $whole;
    }
}
