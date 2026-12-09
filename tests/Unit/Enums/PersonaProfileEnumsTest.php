<?php

use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;

it('offers exactly three emoji frequencies, None first', function () {
    expect(array_map(fn (PersonaEmojiFrequency $level): string => $level->value, PersonaEmojiFrequency::cases()))->toBe(['none', 'occasional', 'frequent'])
        ->and(array_map(fn (PersonaEmojiFrequency $level): string => $level->label(), PersonaEmojiFrequency::cases()))->toBe(['None', 'Occasional', 'Frequent']);
});

it('offers exactly the typing habits a persona has, each with its label', function (string $enum, array $values, array $labels) {
    expect(array_map(fn (BackedEnum $case): string|int => $case->value, $enum::cases()))->toBe($values)
        ->and(array_map(fn (PersonaCasing|PersonaTypos|PersonaTemperament|PersonaActivity $case): string => $case->label(), $enum::cases()))->toBe($labels);
})->with([
    'casing' => [PersonaCasing::class, ['normal', 'lower', 'caps'], ['Normal', 'Lowercase', 'Caps']],
    'typos' => [PersonaTypos::class, ['none', 'some', 'many'], ['None', 'Some', 'Many']],
    'temperament' => [PersonaTemperament::class, ['reserved', 'mixed', 'horny'], ['Reserved', 'Mixed', 'Horny']],
    'activity' => [PersonaActivity::class, ['regular', 'occasional'], ['Regular', 'Occasional']],
]);

it('reads no other value as a habit', function () {
    expect(PersonaEmojiFrequency::tryFrom('constant'))->toBeNull()
        ->and(PersonaCasing::tryFrom('Lower'))->toBeNull()
        ->and(PersonaTypos::tryFrom('few'))->toBeNull()
        ->and(PersonaTemperament::tryFrom('shy'))->toBeNull()
        ->and(PersonaActivity::tryFrom('daily'))->toBeNull();
});
