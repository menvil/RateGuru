<?php

use App\Support\Games\Drafts\PersonaPicksFiller;
use Random\Engine\Mt19937;
use Random\Randomizer;

function seededPersonaPicksFiller(int $seed = 7): PersonaPicksFiller
{
    return new PersonaPicksFiller(new Randomizer(new Mt19937($seed)));
}

it('spreads the strengths of Personas added together from none right to all right', function () {
    $targets = seededPersonaPicksFiller()->spreadTargets(6, 5);
    sort($targets);

    expect($targets)->toBe([0, 1, 2, 3, 4, 5]);
});

it('spreads many Personas over every strength, and gives a lone one a strength in range', function () {
    $targets = seededPersonaPicksFiller()->spreadTargets(40, 5);

    expect($targets)->toHaveCount(40)
        ->and(array_values(array_unique($targets)))->toEqualCanonicalizing([0, 1, 2, 3, 4, 5])
        ->and(seededPersonaPicksFiller()->spreadTargets(1, 5)[0])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(5)
        ->and(seededPersonaPicksFiller()->spreadTargets(0, 5))->toBe([]);
});

it('chooses so that exactly as many rounds as the strength says match their answer', function (int $target) {
    $rounds = [
        'r1' => ['scored' => true, 'answer' => 0],
        'r2' => ['scored' => true, 'answer' => 1],
        'r3' => ['scored' => true, 'answer' => 0],
        'r4' => ['scored' => true, 'answer' => 1],
        'r5' => ['scored' => true, 'answer' => 0],
    ];

    $picks = seededPersonaPicksFiller($target)->picksFor($target, $rounds);

    expect(array_keys($picks))->toBe(array_keys($rounds))
        ->and(PersonaPicksFiller::matches($picks, $rounds))->toBe($target);
})->with([0, 1, 3, 5]);

it('matches every decided round when the strength asks for more, and leaves undecided and pointless rounds to chance', function () {
    $rounds = [
        'r1' => ['scored' => true, 'answer' => 1],
        'r2' => ['scored' => true, 'answer' => null],
        'r3' => ['scored' => false, 'answer' => null],
    ];

    $picks = seededPersonaPicksFiller()->picksFor(3, $rounds);

    expect($picks['r1'])->toBe(1)
        ->and($picks['r2'])->toBeIn([0, 1])
        ->and($picks['r3'])->toBeIn([0, 1])
        ->and(PersonaPicksFiller::matches($picks, $rounds))->toBe(1);
});

it('keeps the choice a round that cannot change the strength already had', function () {
    $rounds = [
        'r1' => ['scored' => true, 'answer' => 0],
        'r2' => ['scored' => false, 'answer' => null],
        'r3' => ['scored' => true, 'answer' => null],
    ];

    $picks = seededPersonaPicksFiller()->picksFor(1, $rounds, ['r1' => 1, 'r2' => 1, 'r3' => 0]);

    expect($picks)->toBe(['r1' => 0, 'r2' => 1, 'r3' => 0]);
});

it('counts a match only in a round that scores and has an answer', function () {
    $rounds = [
        'r1' => ['scored' => true, 'answer' => 0],
        'r2' => ['scored' => false, 'answer' => 0],
        'r3' => ['scored' => true, 'answer' => null],
    ];

    expect(PersonaPicksFiller::matches(['r1' => 0, 'r2' => 0, 'r3' => 0], $rounds))->toBe(1)
        ->and(PersonaPicksFiller::matches(['r1' => 1], $rounds))->toBe(0);
});
