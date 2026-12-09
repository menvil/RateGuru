<?php

use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Support\Personas\PersonaFileReader;

/**
 * The Persona sets a project imports (resources/studio/personas/<project>/):
 * one file per language, each a file `studio:personas:import` takes whole —
 * every entry valid — holding the people who write in that language first,
 * no username in two files, and habits as varied as a forum's regulars.
 */

/**
 * Every language file of every project, by project and language code, each
 * read once for the whole run: the files are the repository's, not a test's.
 *
 * @return array<string, array<string, list<PersonaData>>>
 */
function personaSets(): array
{
    static $read = null;

    if ($read !== null) {
        return $read;
    }

    $sets = [];

    foreach (glob(resource_path('studio/personas/*'), GLOB_ONLYDIR) ?: [] as $project) {
        foreach (glob("{$project}/*.json") ?: [] as $path) {
            $sets[basename($project)][basename($path, '.json')] = app(PersonaFileReader::class)->read($path);
        }
    }

    return $read = $sets;
}

it('keeps every project’s personas in a folder of its own, one file per language, and nothing beside them', function () {
    expect(glob(resource_path('studio/personas/*.json')))->toBe([])
        ->and(array_keys(personaSets()))->toBe(['tits-guru']);

    foreach (personaSets() as $project => $files) {
        expect(array_diff(array_keys($files), array_keys((array) config('locales.supported'))))->toBe([], "{$project}: a file for a language the site does not have");
    }
});

it('gives Tits Guru a set in every language the site has', function () {
    expect(array_keys(personaSets()['tits-guru']))->toEqualCanonicalizing(array_keys((array) config('locales.supported')));
});

it('holds ninety to a hundred personas in each language file, every one read whole', function () {
    foreach (personaSets() as $project => $files) {
        foreach ($files as $code => $personas) {
            expect(count($personas))->toBeGreaterThanOrEqual(90, "{$project}/{$code}")
                ->toBeLessThanOrEqual(100, "{$project}/{$code}");
        }
    }
});

it('puts each persona in the file of the language it writes first', function () {
    foreach (personaSets() as $project => $files) {
        foreach ($files as $code => $personas) {
            foreach ($personas as $persona) {
                expect($persona->languages[0] ?? null)->toBe($code, "{$project}/{$code}: {$persona->username}");
            }
        }
    }
});

it('gives no two personas the same username in any file, nor two of one file the same display name', function () {
    foreach (personaSets() as $project => $files) {
        $usernames = array_merge(...array_values(array_map(
            fn (array $personas): array => array_map(fn (PersonaData $persona): string => (string) $persona->username, $personas),
            $files,
        )));

        expect(array_keys(array_filter(array_count_values($usernames), fn (int $count): bool => $count > 1)))->toBe([], "{$project}: usernames repeated");

        foreach ($files as $code => $personas) {
            $names = array_map(fn (PersonaData $persona): string => mb_strtolower($persona->displayName), $personas);

            expect(array_keys(array_filter(array_count_values($names), fn (int $count): bool => $count > 1)))->toBe([], "{$project}/{$code}: display names repeated");
        }
    }
});

it('uses every habit in the English set', function () {
    $english = personaSets()['tits-guru']['en'];

    foreach ([
        'emojiFrequency' => PersonaEmojiFrequency::cases(),
        'casing' => PersonaCasing::cases(),
        'typos' => PersonaTypos::cases(),
        'temperament' => PersonaTemperament::cases(),
        'activity' => PersonaActivity::cases(),
    ] as $habit => $cases) {
        $used = array_values(array_unique(array_map(fn (PersonaData $persona): string => $persona->{$habit}->value, $english)));

        expect($used)->toEqualCanonicalizing(array_map(fn (BackedEnum $case): string|int => $case->value, $cases), $habit);
    }
});

it('mixes every habit in every language file, never giving all its personas the same', function () {
    foreach (personaSets() as $project => $files) {
        foreach ($files as $code => $personas) {
            foreach (['emojiFrequency', 'casing', 'typos', 'temperament', 'activity'] as $habit) {
                $values = array_unique(array_map(fn (PersonaData $persona): string => $persona->{$habit}->value, $personas));

                expect(count($values))->toBeGreaterThan(1, "{$project}/{$code}: everyone's {$habit} is the same");
            }
        }
    }
});
