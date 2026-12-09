<?php

use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTypos;
use App\Support\StudioAi\StudioDiscussionPersona;
use App\Support\StudioAi\StudioRandom;
use App\Support\StudioAi\StudioTypingHabits;

/**
 * The code types every comment as its Persona types — the model writes
 * clean words only: typos as often as the Persona leaves them, the full stop
 * at the end mostly left off, its casing, and emoji as often as it uses them,
 * its favourites first, never a laughing one on a compliment and none on a
 * disagreement.
 */

/** A Persona with these habits, as the thread's code reads it. */
function typist(array $habits = []): StudioDiscussionPersona
{
    return StudioDiscussionPersona::of(studioPersonaWithProfile($habits));
}

/** The comment typed many times over, each with a draw of its own. */
function typedMany(string $text, StudioDiscussionPersona $persona, array $intents = ['compliment'], int $times = 400, int $seed = 1): array
{
    $typing = new StudioTypingHabits(StudioRandom::seeded($seed));

    return array_map(fn (): string => $typing->type($text, $persona, $intents), range(1, $times));
}

it('types a plain Persona\'s comment as written, leaving off the full stop most of the time', function () {
    $typed = typedMany('She looks great.', typist());
    $dropped = count(array_filter($typed, fn (string $text): bool => $text === 'She looks great'));

    expect(array_values(array_unique($typed)))->toEqualCanonicalizing(['She looks great', 'She looks great.'])
        ->and($dropped / count($typed))->toBeGreaterThan(0.75)->toBeLessThan(0.95)
        // An ellipsis is meant.
        ->and(array_unique(typedMany('Well...', typist())))->toBe(['Well...']);
});

it('puts emoji in as many of a Persona\'s comments as its habit says', function (PersonaEmojiFrequency $frequency, float $least, float $most) {
    $typed = typedMany('Lovely smile', typist(['emoji_frequency' => $frequency]));
    $share = count(array_filter($typed, fn (string $text): bool => $text !== 'Lovely smile')) / count($typed);

    expect($share)->toBeGreaterThanOrEqual($least)->toBeLessThanOrEqual($most);
})->with([
    'none' => [PersonaEmojiFrequency::None, 0.0, 0.0],
    'now and then: about a third' => [PersonaEmojiFrequency::Occasional, 0.22, 0.38],
    'often: about two thirds' => [PersonaEmojiFrequency::Frequent, 0.57, 0.73],
]);

it('puts a Persona\'s favourite emoji first, else one that fits what the comment does', function () {
    $fan = typist(['emoji_frequency' => PersonaEmojiFrequency::Frequent, 'favourite_emoji' => ['🌊']]);
    $plain = typist(['emoji_frequency' => PersonaEmojiFrequency::Frequent]);

    $favourites = array_filter(typedMany('Lovely smile', $fan), fn (string $text): bool => $text !== 'Lovely smile');
    $horny = array_filter(typedMany('Lovely smile', $plain, ['horny']), fn (string $text): bool => $text !== 'Lovely smile');

    expect($favourites)->each->toMatch('/^Lovely smile ?(🌊){1,3}$/u');

    foreach ($horny as $text) {
        expect(mb_substr($text, mb_strlen('Lovely smile')))->toMatch('/^ ?('.implode('|', array_map(preg_quote(...), StudioTypingHabits::POOLS['horny'])).')+$/u');
    }
});

it('never puts a laughing emoji on a compliment, even a favourite one, and none on a disagreement', function () {
    $laugher = typist(['emoji_frequency' => PersonaEmojiFrequency::Frequent, 'favourite_emoji' => ['😂', '🤣']]);

    expect(implode('', typedMany('Lovely smile', $laugher, ['compliment', 'joke'])))->not->toContain('😂')->not->toContain('🤣')
        ->and(array_unique(typedMany('Not for me', $laugher, ['disagreement'])))->toBe(['Not for me'])
        // A joke may laugh.
        ->and(implode('', typedMany('That title though', $laugher, ['joke'])))->toContain('😂');
});

it('types in a Persona\'s casing: all lower case, or capitals for a short comment', function () {
    expect(array_unique(typedMany('She is Gorgeous', typist(['casing' => PersonaCasing::Lower]))))->toBe(['she is gorgeous'])
        ->and(array_unique(typedMany('Damn girl', typist(['casing' => PersonaCasing::Caps]))))->toBe(['DAMN GIRL'])
        ->and(array_unique(typedMany('That is honestly the best smile on the whole site', typist(['casing' => PersonaCasing::Caps]))))
        ->toBe(['That is honestly the best smile on the whole site']);
});

it('leaves a typo in as many of a Persona\'s comments as its habit says, one natural slip and never a double space', function (PersonaTypos $typos, float $least, float $most) {
    $text = "You're so pretty, I love it";
    $typed = typedMany($text, typist(['typos' => $typos]));
    $share = count(array_filter($typed, fn (string $typed): bool => $typed !== $text)) / count($typed);

    expect($share)->toBeGreaterThanOrEqual($least)->toBeLessThanOrEqual($most)
        ->and(implode("\n", $typed))->not->toContain('  ');
})->with([
    'none' => [PersonaTypos::None, 0.0, 0.0],
    'some: about a fifth' => [PersonaTypos::Some, 0.13, 0.27],
    'many: nearly half' => [PersonaTypos::Many, 0.37, 0.53],
]);

it('makes the slips people make', function (string $text, string $pattern) {
    $typing = new StudioTypingHabits(StudioRandom::seeded(3));
    $slipped = array_unique(array_map(fn (): string => $typing->slip($text), range(1, 60)));

    expect(implode("\n", $slipped))->toMatch($pattern)
        ->and($slipped)->each->not->toContain('  ');
})->with([
    'an apostrophe left out' => ["she's gorgeous", '/shes gorgeous/'],
    'your for you\'re' => ["you're stunning", '/your stunning/'],
    'a stretched word' => ['so hot', '/so{3,}|ho{3,}t/'],
    'a stretched word in Cyrillic, past its punctuation' => ['супер…', '/суп(е){3,}р|супер{3,}/u'],
    'no space after a comma' => ['wow, just wow', '/wow,just wow/'],
    'a lowercase i' => ['I need this', '/i need this/'],
]);

it('types a comment of emoji alone with a Persona\'s favourites, or those that fit', function () {
    $typing = new StudioTypingHabits(StudioRandom::seeded(2));

    expect($typing->emojiOnly(typist(['favourite_emoji' => ['🍑']]), ['emoji_only']))->toMatch('/^(🍑){1,3}$/u')
        ->and($typing->emojiOnly(typist(), ['emoji_only', 'horny']))->toMatch('/^('.implode('|', array_map(preg_quote(...), StudioTypingHabits::POOLS['horny'])).'){1,3}$/u');
});
