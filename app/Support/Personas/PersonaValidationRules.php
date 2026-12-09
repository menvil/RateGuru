<?php

namespace App\Support\Personas;

use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Models\PersonaProfile;
use App\Models\User;
use App\Support\Profile\ProfileValidationRules;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The one set of rules a Persona is held to, keyed as the editor's fields:
 * the editor checks a draft with them to put each message by its field, and
 * the Content Studio actions check whatever reaches them with them again, so
 * no request is trusted to have been checked.
 *
 * The public fields follow a member's own (ProfileValidationRules) and the
 * username the rules every account keeps; a display name is required, since
 * it is all a Persona is known by on the site. A Persona writes in at least
 * one of the site's languages — the ones it is installed with
 * (config/locales.php), each once — and its favourite emoji are each one
 * emoji.
 */
final class PersonaValidationRules
{
    /** What a username is made of: lowercase Latin letters, digits and underscores. */
    public const USERNAME_PATTERN = '/\A[a-z0-9_]+\z/';

    /** The longest username, in characters. */
    public const USERNAME_LIMIT = 32;

    /**
     * One emoji, a single character as the eye reads it (a grapheme
     * cluster): a keycap (1️⃣, #️⃣), a flag (two regional indicators), or a
     * pictograph shown as an emoji by default (🙈) or asked to be one with
     * U+FE0F or a skin tone (❤️, 👍🏽) — and whatever joins it into one (😮‍💨).
     * A symbol that reads as text unless asked otherwise (©, ™, ✔), a digit,
     * a letter or a space is none.
     */
    public const EMOJI_PATTERN = '/\A(?=\X\z)(?:[0-9#*]\x{FE0F}?\x{20E3}|\p{Regional_Indicator}{2}|(?!\p{Regional_Indicator})(?:\p{Emoji_Presentation}|\p{Extended_Pictographic}(?:\x{FE0F}|\p{Emoji_Modifier}))[^\p{L}\p{N}\p{Z}\p{Cc}]*)\z/u';

    /**
     * @param  User|null  $persona  the Persona being edited, or null for a new one — which may leave its username to be made from its display name
     * @param  bool  $keepsUsername  whether the username is the one the Persona has: kept as it is, it is not held to today's rules
     * @return array<string, list<mixed>>
     */
    public function rules(?User $persona, bool $keepsUsername = false): array
    {
        $unique = Rule::unique(User::class, 'username');

        return [
            'displayName' => ['required', 'string', 'max:'.ProfileValidationRules::DISPLAY_NAME_LIMIT],
            'username' => match (true) {
                $persona !== null && $keepsUsername => ['required', 'string'],
                default => [
                    $persona === null ? 'nullable' : 'required',
                    'string',
                    'regex:'.self::USERNAME_PATTERN,
                    'max:'.self::USERNAME_LIMIT,
                    $persona === null ? $unique : $unique->ignore($persona->getKey()),
                ],
            },
            'bio' => ['nullable', 'string', 'max:'.ProfileValidationRules::BIO_LIMIT],
            'languages' => ['required', 'array', 'list', 'max:'.PersonaProfile::MOST_LANGUAGES],
            'languages.*' => ['required', 'string', 'distinct', Rule::in(self::languageCodes())],
            'emojiFrequency' => ['required', Rule::enum(PersonaEmojiFrequency::class)],
            'favouriteEmoji' => ['present', 'array', 'list', 'max:'.PersonaProfile::MOST_FAVOURITE_EMOJI],
            'favouriteEmoji.*' => ['required', 'string', 'distinct', 'regex:'.self::EMOJI_PATTERN],
            'casing' => ['required', Rule::enum(PersonaCasing::class)],
            'typos' => ['required', Rule::enum(PersonaTypos::class)],
            'temperament' => ['required', Rule::enum(PersonaTemperament::class)],
            'activity' => ['required', Rule::enum(PersonaActivity::class)],
        ];
    }

    /**
     * The rules a Persona described in a file to import is held to before it
     * is matched with the accounts there are: those a new one is held to,
     * with its username required — the one thing an import knows it by — and
     * whether another account has it left to the import to say
     * (ImportPersonasAction::plan()).
     *
     * @return array<string, list<mixed>>
     */
    public function importRules(): array
    {
        return [
            ...$this->rules(null),
            'username' => ['required', 'string', 'regex:'.self::USERNAME_PATTERN, 'max:'.self::USERNAME_LIMIT],
        ];
    }

    /**
     * What each message says to do.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'displayName.required' => 'Enter a display name.',
            'displayName.max' => 'Keep the display name to '.ProfileValidationRules::DISPLAY_NAME_LIMIT.' characters or fewer.',
            'username.required' => 'Enter a username.',
            'username.regex' => 'Use lowercase letters, numbers and underscores.',
            'username.max' => 'Keep the username to '.self::USERNAME_LIMIT.' characters or fewer.',
            'username.unique' => 'Another account already uses this username. Choose another one.',
            'bio.max' => 'Keep the bio to '.ProfileValidationRules::BIO_LIMIT.' characters or fewer.',
            'languages.required' => 'Choose at least one language it writes in.',
            'languages.max' => 'Choose '.PersonaProfile::MOST_LANGUAGES.' languages or fewer.',
            'languages.array' => 'Choose the languages it writes in.',
            'languages.list' => 'Choose the languages it writes in.',
            'languages.*.distinct' => 'Choose each language once.',
            'languages.*' => 'Choose languages the site is installed with.',
            'emojiFrequency.*' => 'Choose how often it uses emoji.',
            'favouriteEmoji.present' => 'Enter its favourite emoji, or none.',
            'favouriteEmoji.array' => 'Enter its favourite emoji, or none.',
            'favouriteEmoji.list' => 'Enter its favourite emoji, or none.',
            'favouriteEmoji.max' => 'Keep it to '.PersonaProfile::MOST_FAVOURITE_EMOJI.' favourite emoji or fewer.',
            'favouriteEmoji.*.distinct' => 'Enter each emoji once.',
            'favouriteEmoji.*' => 'Enter emoji only, with a space between them.',
            'casing.*' => 'Choose how it capitalises.',
            'typos.*' => 'Choose how many typos it makes.',
            'temperament.*' => 'Choose its temperament.',
            'activity.*' => 'Choose how often it turns up.',
        ];
    }

    /**
     * The languages a Persona may write in: every one the site is installed
     * with, in config order.
     *
     * @return list<string>
     */
    public static function languageCodes(): array
    {
        return array_map(strval(...), array_keys((array) config('locales.supported')));
    }

    /**
     * The draft as it will be stored, once it passes every rule.
     *
     * @throws ValidationException keyed as the editor's fields
     */
    public function validated(PersonaData $data, ?User $persona): PersonaData
    {
        $data = $data->normalized();

        $keepsUsername = $persona !== null && $data->username === $persona->username;

        Validator::make($data->toArray(), $this->rules($persona, $keepsUsername), $this->messages())->validate();

        return $data;
    }
}
