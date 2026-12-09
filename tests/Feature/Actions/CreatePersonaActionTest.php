<?php

use App\Actions\Personas\CreatePersonaAction;
use App\Actions\Users\GenerateUniqueUsernameAction;
use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\Auth\CannotGenerateUsernameException;
use App\Exceptions\Personas\CannotManagePersonaException;
use App\Models\PersonaProfile;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Making a Persona: an ordinary account with the Persona role and its
 * Content Studio profile, created together by an active administrator, with
 * everything that could let anyone in set closed by the server.
 */

/** @return list<string> distinct emoji, more than a persona may keep as favourites */
function personaEmojiChoices(): array
{
    return ['🙈', '👀', '🔥', '😏', '💀', '🥵', '😍', '🤭', '🫡', '🙃', '😬', '🥺'];
}

function createPersona(User $admin, array $data = []): User
{
    return app(CreatePersonaAction::class)->handle($admin, new PersonaData(...[
        'displayName' => 'Max Power',
        'languages' => ['en'],
        ...$data,
    ]));
}

it('makes an active persona and its profile for an active administrator', function () {
    $admin = User::factory()->admin()->create();
    [$first, $second] = supportedLocales();

    $persona = createPersona($admin, [
        'username' => 'max_power',
        'bio' => 'Dogs, mostly.',
        'languages' => [$second, $first],
        'emojiFrequency' => PersonaEmojiFrequency::Occasional,
        'favouriteEmoji' => ['🙈', '👀'],
        'casing' => PersonaCasing::Lower,
        'typos' => PersonaTypos::Some,
        'temperament' => PersonaTemperament::Horny,
        'activity' => PersonaActivity::Regular,
    ])->fresh();

    expect($persona)
        ->role->toBe(UserRole::Persona)
        ->status->toBe(UserStatus::Active)
        ->name->toBe('Max Power')
        ->display_name->toBe('Max Power')
        ->username->toBe('max_power')
        ->bio->toBe('Dogs, mostly.')
        ->and($persona->personaProfile)
        ->languages->toBe([$second, $first])
        ->emoji_frequency->toBe(PersonaEmojiFrequency::Occasional)
        ->favourite_emoji->toBe(['🙈', '👀'])
        ->casing->toBe(PersonaCasing::Lower)
        ->typos->toBe(PersonaTypos::Some)
        ->temperament->toBe(PersonaTemperament::Horny)
        ->activity->toBe(PersonaActivity::Regular)
        ->short_description->toBeNull()
        ->character->toBeNull()
        ->created_by_user_id->toBe($admin->id);
});

it('closes every way in: no password, token, identity or confirmed address, and a unique address on the reserved domain', function () {
    $admin = User::factory()->admin()->create();

    $first = createPersona($admin)->fresh();
    $second = createPersona($admin)->fresh();

    foreach ([$first, $second] as $persona) {
        expect($persona->email)->toMatch('/\Apersona-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}@persona\.invalid\z/')
            ->and($persona->getAuthPassword())->toBeNull()
            ->and($persona->remember_token)->toBeNull()
            ->and($persona->email_verified_at)->toBeNull()
            ->and($persona->hasVerifiedEmail())->toBeFalse()
            ->and($persona->canSignIn())->toBeFalse()
            ->and(SocialAccount::query()->where('user_id', $persona->id)->exists())->toBeFalse();
    }

    expect($first->email)->not->toBe($second->email)
        ->and($first->email)->not->toContain($admin->email)
        ->and($first->email)->not->toContain((string) $first->username);
});

it('gives a new persona a new account\'s trust and an unremarkable regular\'s habits', function () {
    $persona = createPersona(User::factory()->admin()->create())->fresh();

    expect($persona->trust_level)->toBe(10)
        ->and($persona->personaProfile)
        ->languages->toBe(['en'])
        ->emoji_frequency->toBe(PersonaEmojiFrequency::None)
        ->favourite_emoji->toBe([])
        ->casing->toBe(PersonaCasing::Normal)
        ->typos->toBe(PersonaTypos::None)
        ->temperament->toBe(PersonaTemperament::Mixed)
        ->activity->toBe(PersonaActivity::Occasional);
});

it('announces nothing: no Registered event, no mail and no session', function () {
    Event::fake([Registered::class]);
    Mail::fake();
    Notification::fake();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $persona = createPersona($admin);

    Event::assertNotDispatched(Registered::class);
    Mail::assertNothingOutgoing();
    Notification::assertNothingSentTo($persona);
    expect(auth()->id())->toBe($admin->id);
});

it('makes the username from the display name when none is given', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['username' => 'max_power']);

    expect(createPersona($admin, ['displayName' => 'Max Power'])->username)->toBe('max_power_2');
});

it('keeps a valid username it is given', function () {
    expect(createPersona(User::factory()->admin()->create(), ['username' => 'night_owl_7'])->username)->toBe('night_owl_7');
});

it('refuses a username another account has, a member\'s included, and renames nobody', function () {
    $admin = User::factory()->admin()->create();
    $member = User::factory()->create(['username' => 'taken_name']);

    expect(fn () => createPersona($admin, ['username' => 'taken_name']))
        ->toThrow(ValidationException::class);

    expect($member->fresh()->username)->toBe('taken_name')
        ->and(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse();
});

it('says a username taken between the check and the write is taken, rather than writing over it', function () {
    $admin = User::factory()->admin()->create();

    // Taken by somebody else after every check, as a concurrent write would:
    // the database's own constraint is what refuses it.
    User::creating(function (User $user): void {
        if ($user->role === UserRole::Persona) {
            User::withoutEvents(fn () => User::factory()->create(['username' => 'racing_name']));
        }
    });

    try {
        expect(fn () => createPersona($admin, ['username' => 'racing_name']))
            ->toThrow(fn (CannotManagePersonaException $exception) => expect($exception->isUsernameTaken())->toBeTrue());
    } finally {
        User::flushEventListeners();
    }

    expect(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse()
        ->and(PersonaProfile::query()->exists())->toBeFalse();
});

it('tries the next username when a concurrent creation takes the one it made', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['username' => 'max_power']);

    // The generator saw max_power free a moment before somebody took it.
    $generator = Mockery::mock(GenerateUniqueUsernameAction::class);
    $generator->shouldReceive('handle')->twice()->andReturn('max_power', 'max_power_2');
    app()->instance(GenerateUniqueUsernameAction::class, $generator);

    $persona = createPersona($admin, ['displayName' => 'Max Power']);

    expect($persona->username)->toBe('max_power_2')
        ->and(User::query()->where('username', 'max_power')->count())->toBe(1)
        ->and(User::query()->where('role', UserRole::Persona)->count())->toBe(1);
});

it('stops when no username can be made, creating nothing', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['username' => 'max_power']);

    $generator = Mockery::mock(GenerateUniqueUsernameAction::class);
    $generator->shouldReceive('handle')->times(CreatePersonaAction::MAX_CREATE_ATTEMPTS)->andReturn('max_power');
    app()->instance(GenerateUniqueUsernameAction::class, $generator);

    expect(fn () => createPersona($admin))->toThrow(CannotGenerateUsernameException::class)
        ->and(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse();
});

it('leaves no persona without its profile when the profile cannot be written', function () {
    $admin = User::factory()->admin()->create();

    PersonaProfile::creating(function (): void {
        throw new RuntimeException('Simulated profile failure.');
    });

    try {
        expect(fn () => createPersona($admin, ['username' => 'half_made']))->toThrow(RuntimeException::class, 'Simulated profile failure.');
    } finally {
        PersonaProfile::flushEventListeners();
    }

    expect(User::query()->where('username', 'half_made')->exists())->toBeFalse()
        ->and(PersonaProfile::query()->exists())->toBeFalse();
});

it('lets nobody but an active administrator make one', function (Closure $actor) {
    $actor = $actor();

    expect(fn () => createPersona($actor))
        ->toThrow(CannotManagePersonaException::class, 'User is not allowed to manage personas.');

    expect(User::query()->where('role', UserRole::Persona)->whereKeyNot($actor->id)->exists())->toBeFalse()
        ->and(PersonaProfile::query()->exists())->toBeFalse();
})->with([
    'a moderator' => fn () => User::factory()->moderator()->create(),
    'a member' => fn () => User::factory()->create(),
    'a persona' => fn () => User::factory()->persona()->create(),
    'a limited administrator' => fn () => User::factory()->admin()->limited()->create(),
    'a banned administrator' => fn () => User::factory()->admin()->banned()->create(),
    'a shadowbanned administrator' => fn () => User::factory()->admin()->shadowbanned()->create(),
]);

it('asks again on the administrator\'s locked row, so a demotion meanwhile makes nothing', function () {
    $admin = User::factory()->admin()->create();
    $stale = User::query()->findOrFail($admin->id);

    User::query()->whereKey($admin->id)->update(['role' => UserRole::Moderator]);

    expect(fn () => createPersona($stale))->toThrow(CannotManagePersonaException::class)
        ->and(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse();
});

it('holds every field to its limits, whatever reaches it', function (array $data, string $field) {
    $admin = User::factory()->admin()->create();

    expect(fn () => createPersona($admin, $data))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));

    expect(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse();
})->with([
    'no display name' => [['displayName' => '   '], 'displayName'],
    'a display name too long' => [['displayName' => str_repeat('a', 81)], 'displayName'],
    'an uppercase username' => [['username' => 'MaxPower'], 'username'],
    'a username with a space' => [['username' => 'max power'], 'username'],
    'a username too long' => [['username' => str_repeat('a', 33)], 'username'],
    'a bio too long' => [['bio' => str_repeat('a', 501)], 'bio'],
    'no language' => [['languages' => []], 'languages'],
    'a language the site does not have' => [['languages' => ['xx']], 'languages.0'],
    'an uppercase language code' => [['languages' => ['EN']], 'languages.0'],
    'too many languages' => [['languages' => array_slice(supportedLocales(), 0, PersonaProfile::MOST_LANGUAGES + 1)], 'languages'],
    'a favourite emoji that is a word' => [['favouriteEmoji' => ['lol']], 'favouriteEmoji.0'],
    'two emoji as one' => [['favouriteEmoji' => ['🙈👀']], 'favouriteEmoji.0'],
    'too many favourite emoji' => [['favouriteEmoji' => array_slice(personaEmojiChoices(), 0, PersonaProfile::MOST_FAVOURITE_EMOJI + 1)], 'favouriteEmoji'],
    'a language that is no text' => [['languages' => ['en', ['ru']]], 'languages.1'],
    'a favourite emoji that is no text' => [['favouriteEmoji' => ['🙈', ['👀']]], 'favouriteEmoji.1'],
]);

it('takes as many favourite emoji as a persona may have, and no more', function () {
    $persona = createPersona(User::factory()->admin()->create(), [
        'favouriteEmoji' => array_slice(personaEmojiChoices(), 0, PersonaProfile::MOST_FAVOURITE_EMOJI),
    ])->fresh();

    expect($persona->personaProfile->favourite_emoji)->toHaveCount(PersonaProfile::MOST_FAVOURITE_EMOJI);
});

it('takes one emoji as a favourite — a keycap, a flag, a skin tone or a symbol asked to be one — and refuses a symbol that reads as text', function (string $emoji, bool $taken) {
    $admin = User::factory()->admin()->create();
    $create = fn () => createPersona($admin, ['favouriteEmoji' => [$emoji]]);

    if ($taken) {
        expect($create()->fresh()->personaProfile->favourite_emoji)->toBe([$emoji]);

        return;
    }

    expect($create)->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey('favouriteEmoji.0'));
})->with([
    'a keycap' => ["1\u{FE0F}\u{20E3}", true],
    'a hash keycap' => ["#\u{FE0F}\u{20E3}", true],
    'a flag' => ['🇬🇧', true],
    'a skin tone' => ['👍🏽', true],
    'a heart asked to be an emoji' => ["\u{2764}\u{FE0F}", true],
    'a joined emoji' => ['😮‍💨', true],
    'a heart left as text' => ["\u{2764}", false],
    'a copyright sign' => ['©', false],
    'a trade mark sign' => ['™', false],
    'a check mark left as text' => ["\u{2714}", false],
    'a digit' => ['1', false],
    'half a flag' => ["\u{1F1EC}", false],
]);

it('stores the texts as typed, trimmed, an empty one as none, and each language and emoji once', function () {
    [$first, $second] = supportedLocales();
    $others = array_slice(supportedLocales(), 2, PersonaProfile::MOST_LANGUAGES - 2);

    $persona = createPersona(User::factory()->admin()->create(), [
        'displayName' => '  Max   Power ',
        'bio' => '   ',
        'languages' => [" {$second} ", $first, $second, ...$others],
        'favouriteEmoji' => ['🙈', ' 🙈 ', '😮‍💨', '', '👍🏽', '🇬🇧', '❤️'],
    ])->fresh();

    expect($persona->display_name)->toBe('Max Power')
        ->and($persona->bio)->toBeNull()
        ->and($persona->personaProfile->languages)->toBe([$second, $first, ...$others])
        ->and($persona->personaProfile->favourite_emoji)->toBe(['🙈', '😮‍💨', '👍🏽', '🇬🇧', '❤️']);
});

it('logs the persona under its own key, leaving user_id to the signed-in administrator', function () {
    Log::spy();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $persona = createPersona($admin);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'persona.created'
        && $context['persona_id'] === $persona->id
        && $context['admin_id'] === $admin->id
        && $context['user_id'] === $admin->id);
});
