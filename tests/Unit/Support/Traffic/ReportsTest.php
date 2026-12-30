<?php

use App\Support\Traffic\Reports\ReportFigures;
use App\Support\Traffic\Reports\TwoProportionTest;

it('tells whether one version brings more accounts than another', function () {
    expect(TwoProportionTest::compare(1000, 9, 1000, 30)['verdict'])->toBe('too_early')
        ->and(TwoProportionTest::compare(2000, 60, 2000, 30)['verdict'])->toBe('leader')
        ->and(TwoProportionTest::compare(2000, 40, 2000, 30)['verdict'])->toBe('no_difference')
        ->and(TwoProportionTest::compare(2000, 44, 2000, 30))->toMatchArray(['verdict' => 'ahead'])
        ->and(TwoProportionTest::compare(2000, 44, 2000, 30)['needed'])->toBe(5807)
        ->and(TwoProportionTest::erf(1.0))->toEqualWithDelta(0.8427007929, 1e-6);
});

it('has enough to compare versions once every one has its ten accounts, and not a version fewer', function () {
    expect(TwoProportionTest::enoughToCompare(10, 10))->toBeTrue()
        ->and(TwoProportionTest::enoughToCompare(40, 10, 12))->toBeTrue()
        ->and(TwoProportionTest::enoughToCompare(40, 9))->toBeFalse()
        ->and(TwoProportionTest::enoughToCompare(40, 30, 9))->toBeFalse()
        ->and(TwoProportionTest::enoughToCompare())->toBeFalse()
        // The comparison itself draws the line in the same place.
        ->and(TwoProportionTest::compare(1000, 10, 1000, 10)['verdict'])->not->toBe('too_early')
        ->and(TwoProportionTest::compare(1000, 9, 1000, 30)['verdict'])->toBe('too_early');
});

it('reads a row’s rates and its worth against its spend', function () {
    $row = new ReportFigures(visits: 100, opened: 80, started: 40, accounts: 4, knownOpened: 10, spend: '2', valueReal: '2.5', valueExpected: '0.5');

    expect($row->newVisitors())->toBe(70)
        ->and($row->roi())->toBe(50.0)
        ->and($row->costPerAccount())->toBe('0.5000')
        ->and($row->startRate())->toBe(0.5)
        ->and($row->accountRate())->toEqualWithDelta(4 / 70, 1e-12)
        ->and((new ReportFigures)->roi())->toBeNull();
});

it('tells shares apart by how many they are of, not by how many got there', function (array $of, bool $differ) {
    expect(TwoProportionTest::differ(...$of))->toBe($differ)
        ->and(TwoProportionTest::differ($of[2], $of[3], $of[0], $of[1]))->toBe($differ);
})->with([
    'a fall to almost nobody' => [[60, 60, 60, 9], true],
    'a fall to nobody' => [[40, 20, 40, 0], true],
    'as many' => [[60, 30, 60, 30], false],
    'everyone of both' => [[60, 60, 60, 60], false],
    'nobody of either' => [[60, 0, 60, 0], false],
    'too few to tell' => [[6, 6, 6, 0], false],
    'none on one side' => [[60, 30, 0, 0], false],
    'a little' => [[2000, 40, 2000, 30], false],
    'the same share of many more' => [[100, 50, 1000, 500], false],
    'as many of many more' => [[100, 50, 1000, 50], true],
    'just enough to tell, of those who got there' => [[30, 0, 30, 10], true],
    'just enough to tell, of those who didn’t' => [[30, 30, 30, 20], true],
    'one too few to tell' => [[30, 30, 30, 21], false],
]);
