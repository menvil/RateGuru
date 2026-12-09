<?php

use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Enums\UserRole;
use App\Models\PersonaProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What Content Studio keeps about a Persona: one row per account, the
 * languages it writes in and its habits, closed sets the database itself
 * holds to, and nothing of it ever serialized with the account.
 */
it('belongs to one account, and an account has at most one', function () {
    $profile = PersonaProfile::factory()->create();

    expect($profile->user)->toBeInstanceOf(User::class)
        ->and($profile->user->personaProfile->is($profile))->toBeTrue();

    expect(fn () => PersonaProfile::factory()->create(['user_id' => $profile->user_id]))
        ->toThrow(QueryException::class);
});

it('does not make an account a persona by being there', function () {
    $member = User::factory()->create();
    PersonaProfile::factory()->create(['user_id' => $member->id]);

    expect($member->fresh())->role->toBe(UserRole::User)
        ->and($member->fresh()->isPersona())->toBeFalse();
});

it('starts a new profile with the habits of an unremarkable regular', function () {
    $persona = User::factory()->persona()->create();
    DB::table('persona_profiles')->insert(['user_id' => $persona->id, 'created_at' => now(), 'updated_at' => now()]);

    expect(PersonaProfile::query()->where('user_id', $persona->id)->firstOrFail())
        ->emoji_frequency->toBe(PersonaEmojiFrequency::None)
        ->casing->toBe(PersonaCasing::Normal)
        ->typos->toBe(PersonaTypos::None)
        ->temperament->toBe(PersonaTemperament::Mixed)
        ->activity->toBe(PersonaActivity::Occasional)
        ->languages->toBeNull()
        ->favourite_emoji->toBeNull()
        ->short_description->toBeNull()
        ->character->toBeNull()
        ->and(new PersonaProfile)
        ->casing->toBe(PersonaCasing::Normal)
        ->temperament->toBe(PersonaTemperament::Mixed)
        ->activity->toBe(PersonaActivity::Occasional);
});

it('keeps its languages in order and its favourite emoji as given', function () {
    [$first, $second] = supportedLocales();
    $profile = PersonaProfile::factory()->create(['languages' => [$second, $first], 'favourite_emoji' => ['🙈', '😮‍💨']]);

    expect($profile->fresh())
        ->languages->toBe([$second, $first])
        ->favourite_emoji->toBe(['🙈', '😮‍💨'])
        ->and($profile->fresh()->languageCodes())->toBe([$second, $first]);
});

it('tells a persona apart by its languages and temperament', function () {
    [$first, $second] = supportedLocales();
    $profile = PersonaProfile::factory()->create(['languages' => [$second, $first], 'temperament' => PersonaTemperament::Horny]);

    expect(PersonaProfile::summaryOf($profile))->toBe("{$second}, {$first} · Horny")
        ->and(PersonaProfile::summaryOf(new PersonaProfile))->toBe('Mixed')
        ->and(PersonaProfile::summaryOf(null))->toBe('');
});

it('lets the database itself refuse a level outside the closed sets', function (string $column, string $value) {
    $persona = User::factory()->persona()->create();

    expect(fn () => DB::table('persona_profiles')->insert([
        'user_id' => $persona->id,
        $column => $value,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
})->with([
    'an emoji frequency' => ['emoji_frequency', 'constant'],
    'a casing' => ['casing', 'whisper'],
    'typos' => ['typos', 'few'],
    'a temperament' => ['temperament', 'shy'],
    'an activity' => ['activity', 'daily'],
]);

it('remembers its creator through an edit of the creator, and lets go only if the row itself goes', function () {
    $admin = User::factory()->admin()->create();
    $profile = PersonaProfile::factory()->create(['created_by_user_id' => $admin->id]);

    $admin->update(['name' => 'Renamed Admin']);

    expect($profile->fresh()->createdBy->is($admin))->toBeTrue();

    DB::table('users')->where('id', $admin->id)->delete();

    expect($profile->fresh()->created_by_user_id)->toBeNull();
});

it('serializes none of its instructions with the account', function () {
    $persona = PersonaProfile::factory()->create([
        'short_description' => 'SECRET-SHORT',
        'character' => 'SECRET-CHARACTER',
        'speech_style' => 'SECRET-STYLE',
        'topics' => 'SECRET-TOPICS',
        'never_writes_about' => 'SECRET-LIMITS',
        'languages' => ['zh'],
        'favourite_emoji' => ['🦘'],
        'temperament' => PersonaTemperament::Horny,
        'activity' => PersonaActivity::Regular,
    ])->user->load('personaProfile');

    $json = $persona->toJson().json_encode($persona->personaProfile->toArray());

    // `activity` as a key of its own: the account's rating_activity_visibility has the word in it.
    foreach (['SECRET-SHORT', 'SECRET-CHARACTER', 'SECRET-STYLE', 'SECRET-TOPICS', 'SECRET-LIMITS', 'languages', 'zh', 'favourite_emoji', '\\ud83e\\udd98', 'horny', 'casing', 'typos', 'temperament', '"activity"', '"regular"', 'emoji_frequency', 'created_by_user_id'] as $internal) {
        expect($json)->not->toContain($internal);
    }
});

it('has the columns its contract names, with no geography, addresses or schedule', function () {
    expect(Schema::getColumnListing('persona_profiles'))->toEqualCanonicalizing([
        'id', 'user_id', 'short_description', 'character', 'speech_style', 'topics', 'never_writes_about',
        'languages', 'emoji_frequency', 'favourite_emoji', 'casing', 'typos', 'temperament', 'activity',
        'created_by_user_id', 'created_at', 'updated_at',
    ]);
});
