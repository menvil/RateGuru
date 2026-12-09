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

it('keeps a word whole with its combining marks, and splits a script written without spaces into its words', function (string $text, array $words) {
    expect(StudioRepetition::words($text))->toBe($words);
})->with([
    'Hindi, its vowel signs part of the word' => ['नमस्ते दोस्तों क्या हाल है', ['नमस्ते', 'दोस्तों', 'क्या', 'हाल', 'है']],
    'Bengali' => ['আমি তোমাকে ভালোবাসি', ['আমি', 'তোমাকে', 'ভালোবাসি']],
    'Chinese, no spaces' => ['她真的很漂亮我喜欢', ['她', '真的', '很', '漂亮', '我', '喜欢']],
    'Japanese, kana and kanji' => ['彼女は本当に綺麗です', ['彼女', 'は', '本当に', '綺麗', 'です']],
    'Thai, no spaces' => ['สวยมากเลยครับ', ['สวย', 'มาก', 'เลย', 'ครับ']],
]);

it('finds a phrase repeated in a script written without spaces, and in one with combining marks', function () {
    expect(StudioRepetition::sharesRun('她真的很漂亮', StudioRepetition::runs('我觉得她真的很可爱')))->toBeTrue()
        ->and(StudioRepetition::sharesRun('她真的很漂亮', StudioRepetition::runs('真的吗')))->toBeFalse()
        ->and(StudioRepetition::sharesRun('สวยมากเลยครับ', StudioRepetition::runs('น้องสวยมากเลย')))->toBeTrue()
        ->and(StudioRepetition::sharesRun('क्या हाल है', StudioRepetition::runs('दोस्तों क्या हाल है')))->toBeTrue()
        ->and(StudioRepetition::firstWord('彼女は本当に綺麗です'))->toBe('彼女');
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
    'a half point' => ['8.5', true],
    'a score in Arabic-Indic digits' => ['١٠/١٠', true],
    'a bare number in full-width digits' => ['９', true],
    'a number in a longer sentence' => ['I want 2 of those right now', false],
    'a number in a short phrase' => ['Top 10 moment', false],
    'a count' => ['2 people here', false],
    'a count of two words' => ['2 people', false],
    'no number' => ['Gorgeous', false],
]);
