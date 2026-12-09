<?php

namespace App\Data\Personas;

use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Models\PersonaProfile;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Everything Content Studio may set on a Persona, and nothing more: its public
 * display name, username and bio, the languages it writes in — its own first —
 * and its typing habits. There is no room here for a role, a status, trust,
 * an address, a password or a sign-in identity — those are the server's to
 * set, or the moderation actions' to change, never an editor's.
 *
 * A null username asks CreatePersonaAction to make one from the display name.
 */
final readonly class PersonaData
{
    /**
     * @param  list<string>  $languages  site locale codes, its own first
     * @param  list<string>  $favouriteEmoji  one emoji each
     */
    public function __construct(
        public string $displayName,
        public ?string $username = null,
        public ?string $bio = null,
        public array $languages = [],
        public PersonaEmojiFrequency $emojiFrequency = PersonaEmojiFrequency::None,
        public array $favouriteEmoji = [],
        public PersonaCasing $casing = PersonaCasing::Normal,
        public PersonaTypos $typos = PersonaTypos::None,
        public PersonaTemperament $temperament = PersonaTemperament::Mixed,
        public PersonaActivity $activity = PersonaActivity::Occasional,
    ) {}

    /**
     * A Persona as it is stored. A Persona made before it had a profile reads
     * as one with an empty profile, as its first save would leave it.
     */
    public static function of(User $persona, ?PersonaProfile $profile): self
    {
        $profile ??= new PersonaProfile;

        return new self(
            displayName: (string) ($persona->display_name ?: $persona->name),
            username: $persona->username,
            bio: $persona->bio,
            languages: $profile->languageCodes(),
            emojiFrequency: $profile->emoji_frequency,
            favouriteEmoji: array_values(array_filter((array) $profile->favourite_emoji, is_string(...))),
            casing: $profile->casing,
            typos: $profile->typos,
            temperament: $profile->temperament,
            activity: $profile->activity,
        );
    }

    /**
     * As it is stored: the display name on one line, the username and the
     * bio trimmed, and an empty text as no text at all; each language and
     * emoji trimmed, once, in the order given, and none left empty.
     */
    public function normalized(): self
    {
        return new self(
            displayName: self::normalizedName($this->displayName),
            username: self::normalizedText($this->username),
            bio: self::normalizedText($this->bio),
            languages: self::normalizedList($this->languages),
            emojiFrequency: $this->emojiFrequency,
            favouriteEmoji: self::normalizedList($this->favouriteEmoji),
            casing: $this->casing,
            typos: $this->typos,
            temperament: $this->temperament,
            activity: $this->activity,
        );
    }

    /**
     * Keyed as the editor's fields and its validation are.
     *
     * @return array{displayName: string, username: ?string, bio: ?string, languages: list<string>, emojiFrequency: string, favouriteEmoji: list<string>, casing: string, typos: string, temperament: string, activity: string}
     */
    public function toArray(): array
    {
        return [
            'displayName' => $this->displayName,
            'username' => $this->username,
            'bio' => $this->bio,
            'languages' => $this->languages,
            'emojiFrequency' => $this->emojiFrequency->value,
            'favouriteEmoji' => $this->favouriteEmoji,
            'casing' => $this->casing->value,
            'typos' => $this->typos->value,
            'temperament' => $this->temperament->value,
            'activity' => $this->activity->value,
        ];
    }

    /**
     * What an editor was drawn from, in one value: a save holds it up to the
     * Persona as stored now, so a draft made before somebody else's save is
     * refused instead of quietly writing over it.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->normalized()->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * The public half, as `users` holds it. The name and the display name are
     * one and the same for a Persona.
     *
     * @return array{name: string, display_name: string, bio: ?string}
     */
    public function accountAttributes(): array
    {
        return [
            'name' => $this->displayName,
            'display_name' => $this->displayName,
            'bio' => $this->bio,
        ];
    }

    /**
     * The internal half, as `persona_profiles` holds it.
     *
     * @return array{languages: list<string>, emoji_frequency: PersonaEmojiFrequency, favourite_emoji: list<string>, casing: PersonaCasing, typos: PersonaTypos, temperament: PersonaTemperament, activity: PersonaActivity}
     */
    public function profileAttributes(): array
    {
        return [
            'languages' => $this->languages,
            'emoji_frequency' => $this->emojiFrequency,
            'favourite_emoji' => $this->favouriteEmoji,
            'casing' => $this->casing,
            'typos' => $this->typos,
            'temperament' => $this->temperament,
            'activity' => $this->activity,
        ];
    }

    /** A display name as it is stored: on one line, with no space around it. */
    public static function normalizedName(string $value): string
    {
        return Str::squish($value);
    }

    /** A username or a text as it is stored: trimmed, and no text at all when nothing is left. */
    public static function normalizedText(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * A list of languages or emoji as it is stored: each one trimmed, none
     * left empty, and each once, where it first comes. Whatever is no text —
     * a request may carry anything — is left where it is, for the rules to
     * refuse by its place (PersonaValidationRules), never read as text here.
     *
     * @param  array<mixed>  $values
     * @return list<mixed>
     */
    public static function normalizedList(array $values): array
    {
        $kept = [];
        $seen = [];

        foreach ($values as $value) {
            if (! is_string($value)) {
                $kept[] = $value;

                continue;
            }

            $value = trim($value);

            if ($value !== '' && ! isset($seen[$value])) {
                $seen[$value] = true;
                $kept[] = $value;
            }
        }

        return $kept;
    }

    /**
     * Favourite emoji as an editor types them, in one field: each emoji one
     * of them, whatever spaces or commas stand between them.
     *
     * @return list<string>
     */
    public static function emojiFromText(string $text): array
    {
        preg_match_all('/\X/u', $text, $matches);

        return self::normalizedList(array_values(array_filter(
            $matches[0],
            fn (string $cluster): bool => preg_match('/\A[\s,;]+\z/u', $cluster) !== 1,
        )));
    }

    /**
     * Favourite emoji as an editor's one field shows them.
     *
     * @param  list<string>  $emoji
     */
    public static function emojiAsText(array $emoji): string
    {
        return implode(' ', $emoji);
    }
}
