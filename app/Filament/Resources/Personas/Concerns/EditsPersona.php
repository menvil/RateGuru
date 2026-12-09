<?php

namespace App\Filament\Resources\Personas\Concerns;

use App\Actions\Personas\SetPersonaAvatarAction;
use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Exceptions\Personas\CannotManagePersonaException;
use App\Filament\Support\ModerationListFormat;
use App\Models\PersonaProfile;
use App\Models\User;
use App\Services\Media\Exceptions\ImageIngestException;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Support\Personas\PersonaValidationRules;
use App\Support\Profile\ProfileValidationRules;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * A Persona as its editor holds it (PersonaEditor, the drawer over
 * Personas): the public profile — photo, display name, username, bio — the
 * languages it writes in, its own first, and its typing habits: emoji, the
 * favourite ones among them, casing, typos, temperament and how often it
 * turns up.
 *
 * What is typed is a draft until Save in the drawer's footer: the browser
 * compares it to `saved` to count what is unsaved. A chosen photo is part of
 * the draft. The draft is checked with the rules the Content Studio actions
 * check it with again (PersonaValidationRules); nothing in it can carry a
 * role, a status or an address.
 */
trait EditsPersona
{
    public string $displayName = '';

    public string $username = '';

    public string $bio = '';

    /**
     * The languages it writes in, as site locale codes, its own first.
     *
     * @var list<string>
     */
    public array $languages = [];

    /** What the list of languages to add is narrowed to. */
    public string $languageSearch = '';

    public string $emojiFrequency = 'none';

    /** Its favourite emoji, as typed: one field, a space between them. */
    public string $favouriteEmoji = '';

    public string $casing = 'normal';

    public string $typos = 'none';

    public string $temperament = 'mixed';

    public string $activity = 'occasional';

    /**
     * A new photo chosen for the Persona, kept until Save.
     *
     * @var TemporaryUploadedFile|null
     */
    public $photo = null;

    /**
     * The draft as saved, keyed as the browser compares it.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $saved = [];

    /** What each habit means, as the editor says it. */
    public const HABIT_HELP = [
        'casing' => [
            'normal' => 'Capitals where anyone would put them.',
            'lower' => 'Everything in lowercase.',
            'caps' => 'Shouts in capitals.',
        ],
        'typos' => [
            'none' => 'Types cleanly.',
            'some' => 'A typo now and then.',
            'many' => 'Typos in most of what it writes.',
        ],
        'temperament' => [
            'reserved' => 'Keeps it friendly and holds back.',
            'mixed' => 'Flirts now and then.',
            'horny' => 'Openly flirty and horny.',
        ],
        'activity' => [
            'regular' => 'Turns up often.',
            'occasional' => 'Turns up now and then.',
        ],
    ];

    /** How many languages the list offers to add at once, before a search narrows it. */
    public const LANGUAGES_OFFERED = 12;

    /** Takes the photo off the draft. */
    public function clearPhoto(): void
    {
        $this->photo = null;
        $this->resetErrorBag('photo');
    }

    /** Adds a language the site has, after the ones chosen. */
    public function addLanguage(mixed $code): void
    {
        $languages = $this->chosenLanguages();

        if (! is_string($code) || ! in_array($code, PersonaValidationRules::languageCodes(), true)
            || in_array($code, $languages, true) || count($languages) >= PersonaProfile::MOST_LANGUAGES) {
            return;
        }

        $this->languages = [...$languages, $code];
        $this->languageSearch = '';
        $this->resetErrorBag(['languages', 'languages.*']);
    }

    public function removeLanguage(mixed $code): void
    {
        $this->languages = array_values(array_filter($this->chosenLanguages(), fn (string $chosen): bool => $chosen !== $code));
    }

    /** Puts a chosen language first: the one it writes in by default. */
    public function makePrimaryLanguage(mixed $code): void
    {
        $languages = $this->chosenLanguages();

        if (! is_string($code) || ! in_array($code, $languages, true)) {
            return;
        }

        $this->languages = [$code, ...array_values(array_filter($languages, fn (string $chosen): bool => $chosen !== $code))];
    }

    /** @param  array<string, mixed>  $values */
    protected function fillDraft(array $values): void
    {
        $this->displayName = (string) $values['displayName'];
        $this->username = (string) $values['username'];
        $this->bio = (string) $values['bio'];
        $this->languages = $values['languages'] === '' ? [] : explode(',', (string) $values['languages']);
        $this->languageSearch = '';
        $this->emojiFrequency = (string) $values['emojiFrequency'];
        $this->favouriteEmoji = (string) $values['favouriteEmoji'];
        $this->casing = (string) $values['casing'];
        $this->typos = (string) $values['typos'];
        $this->temperament = (string) $values['temperament'];
        $this->activity = (string) $values['activity'];
        $this->photo = null;
    }

    /**
     * A Persona's values as the editor compares them: every value as text —
     * the languages as their codes in order, the emoji as the field shows
     * them.
     *
     * @return array<string, mixed>
     */
    protected static function savedValuesOf(PersonaData $data): array
    {
        return [
            ...array_map(fn (mixed $value): mixed => $value ?? '', $data->toArray()),
            'languages' => implode(',', $data->languages),
            'favouriteEmoji' => PersonaData::emojiAsText($data->favouriteEmoji),
            'photo' => '',
        ];
    }

    /** The draft, as the Content Studio actions take it. Checked by validateDraft() first. */
    protected function draftData(): PersonaData
    {
        return new PersonaData(
            displayName: $this->displayName,
            username: $this->username,
            bio: $this->bio,
            languages: $this->chosenLanguages(),
            emojiFrequency: PersonaEmojiFrequency::from($this->emojiFrequency),
            favouriteEmoji: PersonaData::emojiFromText($this->favouriteEmoji),
            casing: PersonaCasing::from($this->casing),
            typos: PersonaTypos::from($this->typos),
            temperament: PersonaTemperament::from($this->temperament),
            activity: PersonaActivity::from($this->activity),
        );
    }

    /**
     * Checks the draft with the actions' own rules, each message by its field,
     * every value first put as the actions store it (PersonaData::normalized())
     * — so the draft is held to the limits on what would be saved, and spaces
     * around a name, a username or a text are no reason to refuse it.
     */
    protected function validateDraft(?User $persona): void
    {
        $rules = app(PersonaValidationRules::class);

        $this->displayName = PersonaData::normalizedName($this->displayName);
        $this->username = (string) PersonaData::normalizedText($this->username);
        $this->bio = (string) PersonaData::normalizedText($this->bio);
        $this->languages = $this->chosenLanguages();
        $this->favouriteEmoji = PersonaData::emojiAsText(PersonaData::emojiFromText($this->favouriteEmoji));

        $validator = Validator::make([
            'displayName' => $this->displayName,
            'username' => $this->username,
            'bio' => $this->bio,
            'languages' => $this->languages,
            'emojiFrequency' => $this->emojiFrequency,
            'favouriteEmoji' => PersonaData::emojiFromText($this->favouriteEmoji),
            'casing' => $this->casing,
            'typos' => $this->typos,
            'temperament' => $this->temperament,
            'activity' => $this->activity,
            'photo' => $this->photo,
        ], [
            ...$rules->rules($persona, $persona !== null && $this->username === $persona->username),
            // The formats the avatar ingest takes: a photo it would refuse is
            // refused here, before anything else of the Persona is saved.
            'photo' => ['nullable', File::image()->types(config('uploads.images.mimes', ['jpg', 'jpeg', 'png', 'webp']))->max((int) config('uploads.images.max_kilobytes', 5120))],
        ], [
            ...$rules->messages(),
            'photo.image' => 'Choose a JPEG, PNG or WebP image.',
            'photo.mimes' => 'Choose a JPEG, PNG or WebP image.',
            'photo.max' => 'Choose an image of '.number_format((int) config('uploads.images.max_kilobytes', 5120) / 1024, 0).' MB or less.',
        ]);

        $validator->validate();

        $this->resetErrorBag();
    }

    /**
     * Gives the Persona the chosen photo, if it is still what the editor
     * expects (`$fingerprint`, `$avatarAssetId`). A photo that cannot be used
     * leaves the rest saved and says why by the photo, so it can be chosen
     * again; a Persona changed or gone meanwhile is the page's to explain.
     *
     * @throws CannotManagePersonaException when the administrator may not, or the Persona changed or is gone
     */
    protected function savePhoto(User $persona, string $fingerprint, ?int $avatarAssetId): bool
    {
        if ($this->photo === null) {
            return true;
        }

        try {
            app(SetPersonaAvatarAction::class)->handle($this->admin(), $persona, $this->photo, $fingerprint, $avatarAssetId);
        } catch (ImageIngestException $exception) {
            report($exception);
            $this->addError('photo', 'This image can’t be used. Choose another JPEG, PNG or WebP photo.');

            return false;
        } catch (MediaStorageException $exception) {
            // The rest is saved already; the photo can be chosen again.
            report($exception);
            $this->addError('photo', 'The photo couldn’t be stored. Try again in a moment.');

            return false;
        }

        $this->photo = null;

        return true;
    }

    /**
     * What the editor shows besides the draft: the languages chosen and
     * those offered to add, the habits and what each means, the limits, the
     * photo and where the public profile is.
     *
     * @return array<string, mixed>
     */
    protected function editorViewData(?string $savedAvatarUrl): array
    {
        $username = trim($this->username);

        return [
            'languageChoices' => $this->languageChoices(),
            'emojiOptions' => self::optionsOf(PersonaEmojiFrequency::cases()),
            'habits' => [
                'casing' => ['label' => 'Casing', 'options' => self::optionsOf(PersonaCasing::cases()), 'value' => $this->casing],
                'typos' => ['label' => 'Typos', 'options' => self::optionsOf(PersonaTypos::cases()), 'value' => $this->typos],
                'temperament' => ['label' => 'Temperament', 'options' => self::optionsOf(PersonaTemperament::cases()), 'value' => $this->temperament],
                'activity' => ['label' => 'Activity', 'options' => self::optionsOf(PersonaActivity::cases()), 'value' => $this->activity],
            ],
            'habitHelp' => self::HABIT_HELP,
            'limits' => [
                'displayName' => ProfileValidationRules::DISPLAY_NAME_LIMIT,
                'username' => PersonaValidationRules::USERNAME_LIMIT,
                'bio' => ProfileValidationRules::BIO_LIMIT,
                'languages' => PersonaProfile::MOST_LANGUAGES,
                'favouriteEmoji' => PersonaProfile::MOST_FAVOURITE_EMOJI,
            ],
            'avatar' => [
                'url' => $this->photoPreviewUrl() ?? $savedAvatarUrl,
                'initials' => ModerationListFormat::initials($this->displayName !== '' ? $this->displayName : $username),
                'chosen' => $this->photo !== null,
            ],
            'profilePath' => $username !== '' ? '/u/'.$username : null,
        ];
    }

    protected function admin(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected function toast(string $message, string $tone = 'success'): void
    {
        $this->dispatch('rg-admin-toast', message: $message, tone: $tone);
    }

    /**
     * The languages chosen, as codes, each once: whatever a request put in
     * the draft, read as a list of texts.
     *
     * @return list<string>
     */
    private function chosenLanguages(): array
    {
        return PersonaData::normalizedList(array_values(array_filter((array) $this->languages, is_string(...))));
    }

    /**
     * The languages chosen, its own first, and those offered to add: the
     * site's others matching the search by code or name, a few at a time.
     *
     * @return array{chosen: list<array{code: string, label: string, flag: string}>, offered: list<array{code: string, label: string, flag: string}>, full: bool, more: bool}
     */
    private function languageChoices(): array
    {
        $supported = (array) config('locales.supported');
        $describe = fn (string $code): array => [
            'code' => $code,
            'label' => (string) ($supported[$code]['label'] ?? $code),
            'flag' => (string) ($supported[$code]['flag'] ?? ''),
        ];
        $chosen = $this->chosenLanguages();
        $search = mb_strtolower(trim($this->languageSearch));
        $matching = array_values(array_filter(
            array_diff(PersonaValidationRules::languageCodes(), $chosen),
            fn (string $code): bool => $search === ''
                || str_contains($code, $search)
                || str_contains(mb_strtolower((string) ($supported[$code]['label'] ?? '')), $search)
                || str_contains(mb_strtolower((string) ($supported[$code]['native'] ?? '')), $search),
        ));

        return [
            'chosen' => array_map($describe, $chosen),
            'offered' => array_map($describe, array_slice($matching, 0, self::LANGUAGES_OFFERED)),
            'full' => count($chosen) >= PersonaProfile::MOST_LANGUAGES,
            'more' => count($matching) > self::LANGUAGES_OFFERED,
        ];
    }

    /**
     * @param  list<PersonaEmojiFrequency|PersonaCasing|PersonaTypos|PersonaTemperament|PersonaActivity>  $cases
     * @return array<string, string>
     */
    private static function optionsOf(array $cases): array
    {
        return collect($cases)->mapWithKeys(fn (PersonaEmojiFrequency|PersonaCasing|PersonaTypos|PersonaTemperament|PersonaActivity $case): array => [$case->value => $case->label()])->all();
    }

    /** The chosen photo, before it is saved; none when the browser cannot be shown it. */
    private function photoPreviewUrl(): ?string
    {
        if ($this->photo === null || $this->getErrorBag()->has('photo')) {
            return null;
        }

        try {
            return $this->photo->isPreviewable() ? $this->photo->temporaryUrl() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
