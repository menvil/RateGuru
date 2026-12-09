<?php

use App\Actions\Personas\UpdatePersonaAction;
use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\Personas\CannotManagePersonaException;
use App\Models\PersonaProfile;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Editing a Persona: its public profile and its Content Studio profile,
 * together or not at all, by an active administrator, on the rows as they are
 * now — and never over somebody else's save.
 */
function personaWithProfile(array $account = [], array $profile = []): User
{
    return PersonaProfile::factory()
        ->for(User::factory()->persona()->state($account), 'user')
        ->create($profile)
        ->user;
}

/** The Persona as stored now, as an editor drawn from it would hold it. */
function storedPersona(User $persona): PersonaData
{
    $persona = $persona->fresh(['personaProfile']);

    return PersonaData::of($persona, $persona->personaProfile);
}

function updatePersona(User $admin, User $persona, array $changes = [], ?string $fingerprint = null): void
{
    $stored = storedPersona($persona);

    app(UpdatePersonaAction::class)->handle(
        $admin,
        $persona,
        new PersonaData(...[...get_object_vars($stored), ...$changes]),
        $fingerprint ?? $stored->fingerprint(),
    );
}

it('saves the public profile and the Content Studio profile together', function () {
    $admin = User::factory()->admin()->create();
    $persona = personaWithProfile(['username' => 'old_name']);
    [$first, $second] = supportedLocales();

    updatePersona($admin, $persona, [
        'displayName' => 'Night Owl',
        'username' => 'night_owl',
        'bio' => 'Up late.',
        'languages' => [$second, $first],
        'emojiFrequency' => PersonaEmojiFrequency::Frequent,
        'favouriteEmoji' => ['🦉'],
        'casing' => PersonaCasing::Caps,
        'typos' => PersonaTypos::Many,
        'temperament' => PersonaTemperament::Reserved,
        'activity' => PersonaActivity::Regular,
    ]);

    $persona = $persona->fresh(['personaProfile']);

    expect($persona)
        ->name->toBe('Night Owl')
        ->display_name->toBe('Night Owl')
        ->username->toBe('night_owl')
        ->bio->toBe('Up late.')
        ->and($persona->personaProfile)
        ->languages->toBe([$second, $first])
        ->emoji_frequency->toBe(PersonaEmojiFrequency::Frequent)
        ->favourite_emoji->toBe(['🦉'])
        ->casing->toBe(PersonaCasing::Caps)
        ->typos->toBe(PersonaTypos::Many)
        ->temperament->toBe(PersonaTemperament::Reserved)
        ->activity->toBe(PersonaActivity::Regular);
});

it('leaves the texts generation still reads as they were: an edit no longer writes them', function () {
    $persona = personaWithProfile([], ['short_description' => 'Old one-liner', 'character' => 'Old character', 'speech_style' => 'Old style', 'topics' => 'Old topics', 'never_writes_about' => 'Old limits']);

    updatePersona(User::factory()->admin()->create(), $persona, ['displayName' => 'Renamed', 'temperament' => PersonaTemperament::Horny]);

    expect($persona->fresh()->personaProfile)
        ->temperament->toBe(PersonaTemperament::Horny)
        ->short_description->toBe('Old one-liner')
        ->character->toBe('Old character')
        ->speech_style->toBe('Old style')
        ->topics->toBe('Old topics')
        ->never_writes_about->toBe('Old limits');
});

it('changes nothing the editor has no room for: role, status, trust, address, password, tokens, identities', function () {
    $admin = User::factory()->admin()->create();
    $persona = personaWithProfile(['trust_level' => 3]);
    $creator = $persona->personaProfile->created_by_user_id;
    $before = $persona->fresh()->only(['role', 'status', 'trust_level', 'email', 'email_verified_at', 'password', 'remember_token', 'session_generation', 'anonymized_at', 'avatar_asset_id']);

    updatePersona($admin, $persona, ['displayName' => 'Renamed', 'activity' => PersonaActivity::Regular]);

    expect($persona->fresh()->only(array_keys($before)))->toBe($before)
        ->and($persona->fresh()->personaProfile->created_by_user_id)->toBe($creator)
        ->and(SocialAccount::query()->where('user_id', $persona->id)->exists())->toBeFalse();
});

it('keeps the username when only the display name changes', function () {
    $persona = personaWithProfile(['username' => 'max_power', 'name' => 'Max Power', 'display_name' => 'Max Power']);

    updatePersona(User::factory()->admin()->create(), $persona, ['displayName' => 'Maximilian']);

    expect($persona->fresh())->username->toBe('max_power')->display_name->toBe('Maximilian');
});

it('corrects a sanctioned persona\'s settings and leaves it as sanctioned as it was', function (UserStatus $status) {
    $persona = personaWithProfile(['status' => $status]);

    updatePersona(User::factory()->admin()->create(), $persona, ['typos' => PersonaTypos::Some]);

    expect($persona->fresh())->status->toBe($status)
        ->and($persona->fresh()->personaProfile->typos)->toBe(PersonaTypos::Some)
        ->and($persona->fresh()->canCreateContent())->toBeFalse();
})->with([
    'limited' => UserStatus::Limited,
    'banned' => UserStatus::Banned,
    'shadowbanned' => UserStatus::Shadowbanned,
]);

it('edits no account that is not a persona through this action', function (Closure $target) {
    $target = $target();
    $before = $target->fresh()->getAttributes();

    expect(fn () => app(UpdatePersonaAction::class)->handle(
        User::factory()->admin()->create(),
        $target,
        new PersonaData(displayName: 'Taken Over', username: (string) $target->username, languages: ['en']),
        PersonaData::of($target, null)->fingerprint(),
    ))->toThrow(fn (CannotManagePersonaException $exception) => expect($exception->isGone())->toBeTrue());

    expect($target->fresh()->getAttributes())->toBe($before)
        ->and(PersonaProfile::query()->where('user_id', $target->id)->exists())->toBeFalse();
})->with([
    'a member' => fn () => User::factory()->create(),
    'a moderator' => fn () => User::factory()->moderator()->create(),
    'an administrator' => fn () => User::factory()->admin()->create(),
]);

it('never edits a deleted persona', function () {
    $persona = User::factory()->persona()->tombstoned()->create();
    $before = $persona->fresh()->getAttributes();

    expect(fn () => updatePersona(User::factory()->admin()->create(), $persona, ['displayName' => 'Back again', 'languages' => ['en']]))
        ->toThrow(fn (CannotManagePersonaException $exception) => expect($exception->isGone())->toBeTrue());

    expect($persona->fresh()->getAttributes())->toBe($before);
});

it('reads the role and status from the locked row, not from a stale copy', function (array $now) {
    $persona = personaWithProfile();
    $stale = User::query()->findOrFail($persona->id);
    $fingerprint = storedPersona($persona)->fingerprint();

    User::query()->whereKey($persona->id)->update($now);

    expect(fn () => app(UpdatePersonaAction::class)->handle(
        User::factory()->admin()->create(),
        $stale,
        new PersonaData(displayName: 'Stale write', username: (string) $persona->username, languages: ['en']),
        $fingerprint,
    ))->toThrow(fn (CannotManagePersonaException $exception) => expect($exception->isGone())->toBeTrue());

    expect($persona->fresh()->display_name)->not->toBe('Stale write');
})->with([
    'made a member' => [['role' => UserRole::User]],
    'deleted' => [['status' => UserStatus::Deleted]],
]);

it('refuses a draft made before somebody else\'s save, keeping what they saved', function () {
    [$first, $second] = supportedLocales();
    $persona = personaWithProfile(['name' => 'First', 'display_name' => 'First'], ['languages' => [$first]]);
    $drawn = storedPersona($persona)->fingerprint();

    // Another administrator saves first.
    updatePersona(User::factory()->admin()->create(), $persona, ['languages' => [$second, $first]]);

    expect(fn () => updatePersona(User::factory()->admin()->create(), $persona, ['displayName' => 'Mine', 'languages' => ['de']], $drawn))
        ->toThrow(fn (CannotManagePersonaException $exception) => expect($exception->isStale())->toBeTrue());

    expect($persona->fresh()->display_name)->toBe('First')
        ->and($persona->fresh()->personaProfile->languages)->toBe([$second, $first]);
});

it('writes neither row when the second one fails', function () {
    $persona = personaWithProfile(['name' => 'Kept', 'display_name' => 'Kept'], ['temperament' => PersonaTemperament::Mixed]);

    PersonaProfile::updating(function (): void {
        throw new RuntimeException('Simulated profile failure.');
    });

    try {
        expect(fn () => updatePersona(User::factory()->admin()->create(), $persona, ['displayName' => 'Lost', 'temperament' => PersonaTemperament::Horny]))
            ->toThrow(RuntimeException::class, 'Simulated profile failure.');
    } finally {
        PersonaProfile::flushEventListeners();
    }

    expect($persona->fresh()->display_name)->toBe('Kept')
        ->and($persona->fresh()->personaProfile->temperament)->toBe(PersonaTemperament::Mixed);
});

it('refuses a username another account has, and one taken by a concurrent write', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->create(['username' => 'members_name']);
    $persona = personaWithProfile(['username' => 'persona_name']);

    expect(fn () => updatePersona($admin, $persona, ['username' => 'members_name']))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey('username'));

    User::updating(function (User $user): void {
        if ($user->role === UserRole::Persona) {
            User::withoutEvents(fn () => User::factory()->create(['username' => 'racing_name']));
        }
    });

    try {
        expect(fn () => updatePersona($admin, $persona, ['username' => 'racing_name']))
            ->toThrow(fn (CannotManagePersonaException $exception) => expect($exception->isUsernameTaken())->toBeTrue());
    } finally {
        User::flushEventListeners();
    }

    expect($persona->fresh()->username)->toBe('persona_name');
});

it('gives a persona made before profiles existed its profile on its first save', function () {
    $persona = User::factory()->persona()->create();

    updatePersona(User::factory()->admin()->create(), $persona, ['languages' => ['pl']]);

    expect($persona->fresh()->personaProfile)
        ->languages->toBe(['pl'])
        ->temperament->toBe(PersonaTemperament::Mixed)
        ->created_by_user_id->toBeNull();
});

it('lets nobody but an active administrator edit', function (Closure $actor) {
    $persona = personaWithProfile(['name' => 'Kept', 'display_name' => 'Kept']);

    expect(fn () => updatePersona($actor(), $persona, ['displayName' => 'Taken']))
        ->toThrow(CannotManagePersonaException::class, 'User is not allowed to manage personas.');

    expect($persona->fresh()->display_name)->toBe('Kept');
})->with([
    'a moderator' => fn () => User::factory()->moderator()->create(),
    'a member' => fn () => User::factory()->create(),
    'another persona' => fn () => User::factory()->persona()->create(),
    'a banned administrator' => fn () => User::factory()->admin()->banned()->create(),
]);

it('asks again on the administrator\'s locked row, so a sanction meanwhile writes nothing', function () {
    $admin = User::factory()->admin()->create();
    $stale = User::query()->findOrFail($admin->id);
    $persona = personaWithProfile(['name' => 'Kept', 'display_name' => 'Kept']);

    User::query()->whereKey($admin->id)->update(['status' => UserStatus::Limited]);

    expect(fn () => updatePersona($stale, $persona, ['displayName' => 'Taken']))
        ->toThrow(CannotManagePersonaException::class);

    expect($persona->fresh()->display_name)->toBe('Kept');
});

it('does not take a password set straight into the row for a sign-in, or touch it', function () {
    $persona = personaWithProfile();
    User::query()->whereKey($persona->id)->update(['password' => Hash::make('secret')]);
    $hash = $persona->fresh()->password;

    updatePersona(User::factory()->admin()->create(), $persona, ['displayName' => 'Still locked']);

    expect($persona->fresh()->password)->toBe($hash)
        ->and($persona->fresh()->canSignIn())->toBeFalse();
});

it('logs the persona under its own key, leaving user_id to the signed-in administrator', function () {
    Log::spy();
    $admin = User::factory()->admin()->create();
    $persona = personaWithProfile();
    $this->actingAs($admin);

    updatePersona($admin, $persona, ['displayName' => 'Night Owl']);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $message === 'persona.updated'
        && $context['persona_id'] === $persona->id
        && $context['admin_id'] === $admin->id
        && $context['user_id'] === $admin->id);
});
