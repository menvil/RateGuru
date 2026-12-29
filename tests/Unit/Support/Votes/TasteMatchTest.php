<?php

use App\Support\Votes\TasteMatch;

/*
 * The taste match tells how often a guest's waiting votes went with the most popular choice. A tie is the most
 * popular choice too, and the line says so; a vote nobody else has voted beside has nothing to go with.
 */

it('counts a vote that went with the most popular choice, or tied for it', function () {
    $match = TasteMatch::of([
        ['chosen' => 'up', 'counts' => ['up' => 9, 'down' => 1]],
        ['chosen' => 'up', 'counts' => ['up' => 4, 'down' => 4]],
        ['chosen' => 1, 'counts' => [1 => 4, 2 => 3, 3 => 3]],
        ['chosen' => 'down', 'counts' => ['up' => 5, 'down' => 1]],
    ]);

    expect([$match->agreed, $match->votes])->toBe([3, 4]);
});

it('leaves out a vote nobody else has voted beside, from both numbers', function () {
    $match = TasteMatch::of([
        ['chosen' => 'up', 'counts' => ['up' => 0, 'down' => 0]],
        ['chosen' => 2, 'counts' => []],
        ['chosen' => 1, 'counts' => [1 => 0.0, 2 => 0.0]],
        ['chosen' => 'down', 'counts' => ['up' => 2, 'down' => 1]],
    ]);

    expect([$match->agreed, $match->votes])->toBe([0, 1])
        ->and($match->known())->toBeFalse()
        ->and($match->votesToGo())->toBe(2);
});

it('tells no match from three votes on posts nobody else voted on', function () {
    $match = TasteMatch::of(array_fill(0, 3, ['chosen' => 'up', 'counts' => ['up' => 0, 'down' => 0]]));

    expect($match->known())->toBeFalse()
        ->and($match->percent())->toBe(0)
        ->and($match->votesToGo())->toBe(TasteMatch::FROM_VOTES);
});

it('counts only the votes compared toward telling the match, however many others there are', function () {
    $alone = ['chosen' => 'up', 'counts' => ['up' => 0, 'down' => 0]];
    $compared = ['chosen' => 'up', 'counts' => ['up' => 3, 'down' => 1]];

    $twoOfThem = TasteMatch::of([$compared, $alone, $alone, $alone, $alone, $compared]);
    $third = TasteMatch::of([$compared, $alone, $alone, $alone, $alone, $compared, $compared]);

    expect($twoOfThem->votesToGo())->toBe(1)
        ->and($twoOfThem->known())->toBeFalse()
        ->and($third->votesToGo())->toBe(0)
        ->and($third->known())->toBeTrue()
        ->and($third->percent())->toBe(100);
});
