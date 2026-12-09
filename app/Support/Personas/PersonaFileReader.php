<?php

namespace App\Support\Personas;

use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Exceptions\Personas\InvalidPersonaFileException;
use Illuminate\Support\Facades\Validator;
use JsonException;

/**
 * Reads a file of Personas to import (`studio:personas:import`): a JSON list
 * of objects, each with exactly PersonaData's fields — none missing, none
 * besides — each value of its type and held to the rules a Persona made in
 * the editor is (PersonaValidationRules::importRules()), as it would be
 * stored, and every username once.
 *
 * The whole file is read before anything is said of it, so every problem in
 * it is listed at once, and a file with any is refused whole: an import
 * never starts from a file it could finish only in part.
 *
 * Nothing of any one project is here: which Personas a project has is its
 * files' to say — one per language (docs/architecture/studio-personas.md).
 */
final class PersonaFileReader
{
    /** The fields of every entry, as PersonaData names them. */
    public const FIELDS = [
        'displayName',
        'username',
        'bio',
        'languages',
        'emojiFrequency',
        'favouriteEmoji',
        'casing',
        'typos',
        'temperament',
        'activity',
    ];

    /** The fields an entry may leave empty, with null. */
    private const NULLABLE = ['bio'];

    /** The fields that hold a list of texts. */
    private const LISTS = ['languages', 'favouriteEmoji'];

    /** The largest file read, in bytes: room for far more Personas than a project has. */
    public const MOST_BYTES = 4 * 1024 * 1024;

    public function __construct(private readonly PersonaValidationRules $rules) {}

    /**
     * @return list<PersonaData> in the file's order, as each would be stored
     *
     * @throws InvalidPersonaFileException with every problem found
     */
    public function read(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw InvalidPersonaFileException::because(["{$path} is not a file that can be read."]);
        }

        if (filesize($path) > self::MOST_BYTES) {
            throw InvalidPersonaFileException::because(["{$path} is larger than ".(self::MOST_BYTES / 1024 / 1024).' MB.']);
        }

        try {
            $entries = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidPersonaFileException::because(["{$path} is not valid JSON: {$exception->getMessage()}."]);
        }

        if (! is_array($entries) || ! array_is_list($entries) || $entries === []) {
            throw InvalidPersonaFileException::because(['The file must hold a JSON list of Personas, at least one.']);
        }

        $problems = [];
        $personas = [];
        $entryOf = [];

        foreach ($entries as $index => $entry) {
            $label = 'Entry '.($index + 1);
            $persona = $this->entry($entry, $label, $problems);

            if ($persona === null) {
                continue;
            }

            $username = (string) $persona->username;

            if (isset($entryOf[$username])) {
                $problems[] = "{$label} ({$username}): the username is entry {$entryOf[$username]}’s too.";

                continue;
            }

            $entryOf[$username] = $index + 1;
            $personas[] = $persona;
        }

        if ($problems !== []) {
            throw InvalidPersonaFileException::because($problems);
        }

        return $personas;
    }

    /**
     * One entry as it would be stored, or none — with what is wrong with it
     * added to the problems.
     *
     * @param  list<string>  $problems
     */
    private function entry(mixed $entry, string $label, array &$problems): ?PersonaData
    {
        if (! is_array($entry) || array_is_list($entry)) {
            $problems[] = "{$label}: must be an object with a Persona’s fields.";

            return null;
        }

        if (is_string($entry['username'] ?? null) && trim($entry['username']) !== '') {
            $label .= ' ('.trim($entry['username']).')';
        }

        $found = count($problems);
        $missing = array_values(array_diff(self::FIELDS, array_keys($entry)));
        $unknown = array_values(array_diff(array_keys($entry), self::FIELDS));

        if ($missing !== []) {
            $problems[] = "{$label}: missing ".implode(', ', $missing).'.';
        }

        if ($unknown !== []) {
            $problems[] = "{$label}: no such field as ".implode(', ', array_map(strval(...), $unknown)).'.';
        }

        foreach (array_intersect(self::FIELDS, array_keys($entry)) as $field) {
            $value = $entry[$field];
            $fits = match (true) {
                in_array($field, self::LISTS, true) => is_array($value) && array_is_list($value) && array_filter($value, is_string(...)) === $value,
                in_array($field, self::NULLABLE, true) => $value === null || is_string($value),
                default => is_string($value),
            };

            if (! $fits) {
                $problems[] = "{$label}: {$field} must be ".match (true) {
                    in_array($field, self::LISTS, true) => 'a list of texts.',
                    in_array($field, self::NULLABLE, true) => 'text, or null.',
                    default => 'text.',
                };
            }
        }

        if (count($problems) > $found) {
            return null;
        }

        // As PersonaData::normalized() stores them, so the rules hold the
        // values that would be written.
        $values = [
            'displayName' => PersonaData::normalizedName($entry['displayName']),
            'username' => PersonaData::normalizedText($entry['username']),
            'bio' => PersonaData::normalizedText($entry['bio']),
            'languages' => PersonaData::normalizedList($entry['languages']),
            'emojiFrequency' => $entry['emojiFrequency'],
            'favouriteEmoji' => PersonaData::normalizedList($entry['favouriteEmoji']),
            'casing' => $entry['casing'],
            'typos' => $entry['typos'],
            'temperament' => $entry['temperament'],
            'activity' => $entry['activity'],
        ];

        $validator = Validator::make($values, $this->rules->importRules(), $this->rules->messages());

        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $field => $messages) {
                $problems[] = "{$label}: {$field} — {$messages[0]}";
            }

            return null;
        }

        return new PersonaData(
            displayName: $values['displayName'],
            username: $values['username'],
            bio: $values['bio'],
            languages: $values['languages'],
            emojiFrequency: PersonaEmojiFrequency::from($values['emojiFrequency']),
            favouriteEmoji: $values['favouriteEmoji'],
            casing: PersonaCasing::from($values['casing']),
            typos: PersonaTypos::from($values['typos']),
            temperament: PersonaTemperament::from($values['temperament']),
            activity: PersonaActivity::from($values['activity']),
        );
    }
}
