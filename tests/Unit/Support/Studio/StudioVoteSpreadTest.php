<?php

use App\Support\Studio\StudioVoteSpread;

/*
 * Where a run of prepared votes comes within its spread: the first at its
 * start and the last at its end, most of them soon and fewer and fewer after,
 * at gaps of their own — never even steps — and the same run at the same
 * moments every time.
 */

it('starts the first vote at the spread\'s start and the last at its end, none before the one before', function (int $count) {
    $moments = StudioVoteSpread::moments($count, 21_600, 'comment:1:7');

    expect($moments)->toHaveCount($count)
        ->and($moments[0])->toBe(0)
        ->and($moments[$count - 1])->toBe(21_600);

    $sorted = $moments;
    sort($sorted);

    expect($moments)->toBe($sorted);
})->with([2, 3, 10, 80]);

it('brings most votes soon, then fewer and fewer, at uneven gaps', function () {
    foreach (['comment:1:7', 'comment:1:p12', 'post:4'] as $salt) {
        $moments = StudioVoteSpread::moments(60, 21_600, $salt);
        $gaps = array_map(fn (int $at, int $before): int => $at - $before, array_slice($moments, 1), array_slice($moments, 0, -1));
        $early = count(array_filter($moments, fn (int $at): bool => $at < 21_600 / 2));

        // A rate falling to e^-3 of its first brings three in four in the first half; even steps bring half.
        expect($early)->toBeGreaterThan(36)
            ->and(array_sum(array_slice($gaps, 0, 20)))->toBeLessThan(array_sum(array_slice($gaps, -20)))
            ->and(count(array_unique($gaps)))->toBeGreaterThan(20);
    }
});

it('lays the same run out the same way every time, another run its own way, and only stretches it over a longer spread', function () {
    $run = StudioVoteSpread::moments(12, 3_600, 'comment:1:7');

    expect(StudioVoteSpread::moments(12, 3_600, 'comment:1:7'))->toBe($run)
        ->and(StudioVoteSpread::moments(12, 3_600, 'comment:1:8'))->not->toBe($run);

    $longer = StudioVoteSpread::moments(12, 7_200, 'comment:1:7');

    foreach ($run as $place => $at) {
        expect(abs($longer[$place] - 2 * $at))->toBeLessThanOrEqual(1);
    }
});

it('puts one vote, or a run with no spread, at the start', function () {
    expect(StudioVoteSpread::moments(1, 3_600, 'post:1'))->toBe([0])
        ->and(StudioVoteSpread::moments(3, 0, 'post:1'))->toBe([0, 0, 0])
        ->and(StudioVoteSpread::moments(0, 3_600, 'post:1'))->toBe([]);
});
