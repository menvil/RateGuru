<?php

use App\Support\StudioAi\StudioImageDescription;

/*
 * A description is refused only when it is not one: a field missing or one
 * too many, a value of the wrong type, a summary that says nothing. Lengths
 * are the code's to keep, never the instructions': too long is cut at a word,
 * too many keeps the first, so a paid answer is never thrown away for being
 * long.
 */

function describedFields(array $overrides = []): array
{
    return array_replace([
        'summary' => 'A woman leans on a railing by the sea.',
        'subjects' => ['a woman'],
        'actions' => ['leaning on a railing'],
        'setting' => 'A seaside terrace.',
        'composition' => 'Waist up, soft light.',
        'notable_details' => [],
        'visible_text' => [],
        'uncertainties' => [],
        'viewer_notes' => [
            'presentation' => 'presents as a woman',
            'body' => 'slim',
            'face' => 'smiling at the camera',
            'hair_and_style' => 'long dark hair',
            'pose_and_mood' => 'relaxed',
            'about_her' => ['her smile'],
            'in_scene' => ['the sea'],
        ],
    ], $overrides);
}

it('cuts a text past its limit at a word, never mid-character, and says so with an ellipsis', function () {
    $description = StudioImageDescription::from(describedFields([
        'summary' => str_repeat('Очень красивая фотография моря. ', 40),
        'setting' => str_repeat('terrace ', 80),
    ]));

    expect(mb_strlen($description->summary))->toBeLessThanOrEqual(StudioImageDescription::SUMMARY_MAX_CHARS)
        ->and($description->summary)->toEndWith('…')->and(mb_check_encoding($description->summary, 'UTF-8'))->toBeTrue()
        ->and(mb_strlen($description->setting))->toBeLessThanOrEqual(StudioImageDescription::TEXT_MAX_CHARS)
        ->and($description->setting)->toEndWith('terrace…');
});

it('keeps the first entries of a list past its limit, each on one line and within its own, leaving out an empty one', function () {
    $notes = describedFields()['viewer_notes'];
    $description = StudioImageDescription::from(describedFields([
        'subjects' => [...array_map(fn (int $i): string => "subject {$i}", range(1, 15)), ''],
        'actions' => ["two\nlines", '   '],
        'viewer_notes' => [...$notes, 'about_her' => array_map(fn (int $i): string => "detail {$i} ".str_repeat('long ', 60), range(1, 14)), 'body' => str_repeat('curvy ', 100)],
    ]));

    expect($description->subjects)->toHaveCount(StudioImageDescription::LIST_MAX_ITEMS)
        ->and($description->subjects[0])->toBe('subject 1')
        ->and($description->actions)->toBe(['two lines'])
        ->and($description->aboutHer())->toHaveCount(StudioImageDescription::LIST_MAX_ITEMS)
        ->and(max(array_map(mb_strlen(...), $description->aboutHer())))->toBeLessThanOrEqual(StudioImageDescription::ITEM_MAX_CHARS)
        ->and(mb_strlen($description->viewerNotes['body']))->toBeLessThanOrEqual(StudioImageDescription::TEXT_MAX_CHARS);
});

it('makes a control character a space rather than refusing the answer', function () {
    expect(StudioImageDescription::from(describedFields(['composition' => "Waist up,\tsoft light."]))->composition)->toBe('Waist up, soft light.');
});

it('refuses what is not a description', function (array $fields) {
    expect(StudioImageDescription::from($fields))->toBeNull();
})->with([
    'a summary that says nothing' => [describedFields(['summary' => '   '])],
    'a field missing' => [array_diff_key(describedFields(), ['setting' => true])],
    'a field too many' => [[...describedFields(), 'mood' => 'calm']],
    'a list that is no list' => [describedFields(['subjects' => 'a woman'])],
    'an entry that is no text' => [describedFields(['subjects' => [7]])],
    'viewer notes missing a field' => [describedFields(['viewer_notes' => ['presentation' => 'x']])],
]);

it('reads the same description back as it keeps it', function () {
    $description = StudioImageDescription::from(describedFields(['summary' => str_repeat('word ', 200)]));

    expect(StudioImageDescription::from($description->toArray())?->hash())->toBe($description->hash());
});
