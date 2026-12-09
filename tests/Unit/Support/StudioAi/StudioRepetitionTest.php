<?php

use App\Support\StudioAi\StudioRepetition;

/*
 * The checks the code holds what the model wrote to: a run of three words
 * shared with a text already used, the word a text opens with, and whether a
 * text is a rating — the same in every language, emoji and punctuation only
 * dividing words, an apostrophe inside a word dropped.
 */

it('reads words in lower case, in any script, an apostrophe inside a word dropped and emoji dividing them', function () {
    expect(StudioRepetition::words("You're SO hot🔥🔥, Красотка!"))->toBe(['youre', 'so', 'hot', 'красотка'])
        ->and(StudioRepetition::words('Wie schön sie ist'))->toBe(['wie', 'schön', 'sie', 'ist'])
        ->and(StudioRepetition::words('🔥🔥🔥'))->toBe([]);
});

it('finds a run of three words two texts share, whatever their case, punctuation or emoji', function (string $text, string $used, bool $shares) {
    expect(StudioRepetition::sharesRun($text, StudioRepetition::runs($used)))->toBe($shares);
})->with([
    'the same three words' => ['Wow she is so pretty', 'honestly she is SO cute', true],
    'in another case and with emoji' => ['SHE IS SO 😍', 'she is so', true],
    'an apostrophe dropped by a typo' => ['youre so hot', "You're so hot!", true],
    'two words only' => ['she is', 'she is so', false],
    'the same words in another order' => ['so she is', 'she is so', false],
    'in Russian' => ['Какая же она красивая', 'боже какая же она', true],
    'nothing shared' => ['Lovely light here', 'Gorgeous boats there', false],
]);

it('holds a text against every run of many texts at once', function () {
    $runs = StudioRepetition::runsOf(['The usual suspects again', 'Okay I am blushing']);

    expect(StudioRepetition::sharesRun('okay i am done', $runs))->toBeTrue()
        ->and(StudioRepetition::sharesRun('usual suspects here', $runs))->toBeFalse()
        ->and(StudioRepetition::sharesRun('anything at all', []))->toBeFalse();
});

it('says the word a text opens with, past any punctuation or emoji', function () {
    expect(StudioRepetition::firstWord('  …Okay, wow'))->toBe('okay')
        ->and(StudioRepetition::firstWord('🔥 Damn'))->toBe('damn')
        ->and(StudioRepetition::firstWord('🔥🔥'))->toBeNull();
});

it('tells a rating from a comment with a number in it', function (string $text, bool $rating) {
    expect(StudioRepetition::isRating($text))->toBe($rating);
})->with([
    'a score out of ten' => ['Solid 9/10', true],
    'eleven out of ten' => ['11/10 would again', true],
    'out of, in words' => ['easily 8 out of 10', true],
    'in Russian' => ['10 из 10', true],
    'a bare number' => ['10!', true],
    'a short adjective and a number' => ['solid 8', true],
    'a number in a longer sentence' => ['I want 2 of those right now', false],
    'no number' => ['Gorgeous', false],
]);
