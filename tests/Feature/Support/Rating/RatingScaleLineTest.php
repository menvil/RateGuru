<?php

use App\Models\RatingOption;
use App\Support\Rating\RatingScaleLine;

/**
 * A line of $own options of the question's own (ids 1 to $own) and a regional scale over it whose options
 * (ids 101, 102, …) end where $ends say.
 *
 * @param  list<float>  $ends
 * @return array{0: RatingScaleLine, 1: list<int>, 2: list<int>} the line, its own option ids, the scale's
 */
function scaleLineOver(int $own, array $ends): array
{
    $ownOptions = array_map(fn (int $n): RatingOption => new RatingOption(['id' => $n, 'sort_order' => $n * 10, 'is_active' => true]), range(1, $own));
    $from = 0.0;
    $regional = [];

    foreach ($ends as $index => $to) {
        $regional[] = new RatingOption(['id' => 101 + $index, 'rating_scale_id' => 1, 'range_from' => $from, 'range_to' => $to, 'is_active' => true]);
        $from = $to;
    }

    return [RatingScaleLine::of($ownOptions, $regional), range(1, $own), array_map(fn (int $index): int => 101 + $index, array_keys($ends))];
}

it('reads twenty votes for the fifth of six European sizes as four, twelve and four of the ten', function () {
    [$line, $own] = scaleLineOver(10, [1.6667, 3.3333, 5.0, 6.6667, 8.3333, 10.0]);

    $results = $line->results([105 => 20], $own);

    expect($line->segment(105))->toBe([6.6667, 8.3333])
        ->and(array_map(fn (float $share): float => round($share, 2), array_filter($line->shares(105, $own))))->toBe([7 => 0.2, 8 => 0.6, 9 => 0.2])
        ->and(array_column($results, 'count', null))->toBe([0, 0, 0, 0, 0, 0, 4, 12, 4, 0])
        ->and($results[8]['percent'])->toBe(60.0);
});

it('reads them as four, fourteen and two when Europe has seven sizes', function () {
    [$line, $own] = scaleLineOver(10, [1.4286, 2.8571, 4.2857, 5.7143, 7.1429, 8.5714, 10.0]);

    $results = $line->results([105 => 20], $own);

    expect(array_map(fn (float $share): float => round($share, 1), array_filter($line->shares(105, $own))))->toBe([6 => 0.2, 7 => 0.7, 8 => 0.1])
        ->and([$results[6]['count'], $results[7]['count'], $results[8]['count']])->toBe([4, 14, 2]);
});

it('keeps a vote whole in the scale it was cast in', function () {
    [$line, , $europe] = scaleLineOver(10, [1.6667, 3.3333, 5.0, 6.6667, 8.3333, 10.0]);

    expect($line->results([105 => 20], $europe)[105])->toBe(['exact' => 20.0, 'count' => 20, 'percent' => 100.0]);
});

it('lays a vote of a finer scale inside a coarser one, or over two of its options', function () {
    [$line, , $europe] = scaleLineOver(10, [1.6667, 3.3333, 5.0, 6.6667, 8.3333, 10.0]);

    expect(round($line->shares(8, $europe)[105], 4))->toBe(1.0)
        ->and(round($line->shares(7, $europe)[104], 2))->toBe(0.67)
        ->and(round($line->shares(7, $europe)[105], 2))->toBe(0.33);
});

it('reads a vote for 4.70 to 6.20 mostly as the sixth answer, the fifth and seventh getting their shares', function () {
    [$line, $own] = scaleLineOver(10, [4.7, 6.2, 10.0]);

    expect(array_map(fn (float $share): float => round($share, 2), array_filter($line->shares(102, $own))))->toBe([5 => 0.2, 6 => 0.67, 7 => 0.13])
        ->and($line->reading(102, $own))->toBe([5, 6]);
});

it('reads a wide vote over a fine scale as every option it covers', function () {
    [$line, $own] = scaleLineOver(15, [7.5, 15.0]);

    expect($line->reading(101, $own))->toBe([1, 2, 3, 4, 5, 6, 7, 8]);
});

it('makes the shares whole numbers that add up to the votes, the larger remainders first', function () {
    expect(RatingScaleLine::wholeNumbers([1 => 0.5, 2 => 0.5, 3 => 1.0]))->toBe([1 => 1, 2 => 0, 3 => 1])
        ->and(RatingScaleLine::wholeNumbers([1 => 3.9996, 2 => 12.0008, 3 => 3.9996]))->toBe([1 => 4, 2 => 12, 3 => 4])
        ->and(RatingScaleLine::wholeNumbers([1 => 2.4, 2 => 2.7, 3 => 1.9]))->toBe([1 => 2, 2 => 3, 3 => 2]);
});

it('counts a vote with no place on the line toward the whole, as an archived answer always has', function () {
    $archived = new RatingOption(['id' => 3, 'sort_order' => 30, 'is_active' => false, 'archived_at' => now()]);
    $line = RatingScaleLine::of([
        new RatingOption(['id' => 1, 'sort_order' => 10, 'is_active' => true]),
        new RatingOption(['id' => 2, 'sort_order' => 20, 'is_active' => true]),
        $archived,
    ]);

    $results = $line->results([1 => 1, 3 => 1], [1, 2]);

    expect($line->length)->toBe(2)
        ->and($line->segment(3))->toBeNull()
        ->and($line->reading(3, [1, 2]))->toBe([])
        ->and($results[1])->toBe(['exact' => 1.0, 'count' => 1, 'percent' => 50.0])
        ->and($results[2]['count'])->toBe(0);
});

it('gives tied remainders to the first, floating noise aside', function () {
    // Two votes for 0.3–2.7 over three: 7/12, 5/6 and 7/12 of them.
    [$line, $own] = scaleLineOver(3, [0.3, 2.7, 3.0]);

    expect(array_column($line->results([102 => 2], $own), 'count'))->toBe([1, 1, 0]);
});

it('reads a vote as the option of a view it overlaps most', function () {
    [$line, $own, $europe] = scaleLineOver(10, [1.6667, 3.3333, 5.0, 6.6667, 8.3333, 10.0]);

    expect($line->mainReading(105, $own))->toBe(8)
        ->and($line->mainReading(105, $europe))->toBe(105)
        ->and($line->mainReading(7, $europe))->toBe(104);
});
