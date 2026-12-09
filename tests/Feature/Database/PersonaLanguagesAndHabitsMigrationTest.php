<?php

use App\Actions\Personas\ImportPersonasAction;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Enums\UserRole;
use App\Models\PersonaProfile;
use App\Models\User;
use App\Support\Personas\PersonaFileReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A Persona becomes an account, the languages it writes in and its habits:
 * every Persona there is keeps its account as it was and writes in English,
 * the ones the English set describes take their habits from it — so the set
 * imported again finds them here already — and the reply settings go. down()
 * puts them back.
 */

function personaLanguagesMigration(): object
{
    return require database_path('migrations/2026_12_08_100000_add_languages_and_habits_to_persona_profiles_table.php');
}

/** The written character this migration found still there, dropped since by the migration that drops it: put back first. */
function personaCharacterBeforeLanguages(): void
{
    (require database_path('migrations/2026_12_09_100300_drop_character_columns_from_persona_profiles_table.php'))->down();
}

/**
 * An account and its profile as the table held them before: a character,
 * how often it uses emoji and reply settings, written straight into the old
 * columns. A Persona's, unless the account is given another role.
 *
 * @param  array<string, mixed>  $account
 */
function personaBeforeLanguages(array $account, string $character, string $emoji = 'none'): User
{
    $persona = User::factory()->persona()->create($account);

    DB::table('persona_profiles')->insert([
        'user_id' => $persona->id,
        'short_description' => 'Old one-liner',
        'character' => $character,
        'emoji_frequency' => $emoji,
        'engagement' => 'low',
        'max_replies_per_day' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $persona;
}

it('keeps every persona as it was, writing in English, with the English set’s habits for the ones it describes', function () {
    $set = collect(json_decode((string) file_get_contents(resource_path('studio/personas/tits-guru/en.json')), true))->keyBy('username');
    $gary = $set['pickuplinegary'];
    $greeter = $set['hiyeshello'];
    personaCharacterBeforeLanguages();
    personaLanguagesMigration()->down();

    $inSet = personaBeforeLanguages(['username' => $gary['username'], 'name' => $gary['displayName'], 'display_name' => $gary['displayName'], 'bio' => $gary['bio']], 'Corny.', $gary['emojiFrequency']);
    // Its emoji edited since: the migration leaves what an administrator chose.
    $ownMade = personaBeforeLanguages(['username' => 'made_by_hand', 'name' => 'Hand Made', 'display_name' => 'Hand Made', 'bio' => 'Mine.'], 'Calm.', 'frequent');
    // A member who happens to have a username of the set, and a profile row: no Persona of it.
    $member = personaBeforeLanguages(['username' => $greeter['username'], 'role' => UserRole::User], 'Not a persona.');
    $accounts = User::query()->whereKey([$inSet->id, $ownMade->id])->orderBy('id')->get()->map(fn (User $account): array => $account->getAttributes())->all();

    personaLanguagesMigration()->up();

    expect(Schema::hasColumns('persona_profiles', ['languages', 'favourite_emoji', 'casing', 'typos', 'temperament', 'activity']))->toBeTrue()
        ->and(Schema::hasColumn('persona_profiles', 'engagement'))->toBeFalse()
        ->and(Schema::hasColumn('persona_profiles', 'max_replies_per_day'))->toBeFalse()
        ->and(User::query()->whereKey([$inSet->id, $ownMade->id])->orderBy('id')->get()->map(fn (User $account): array => $account->getAttributes())->all())->toBe($accounts);

    expect(PersonaProfile::query()->where('user_id', $inSet->id)->firstOrFail())
        ->languages->toBe(['en'])
        ->emoji_frequency->toBe(PersonaEmojiFrequency::from($gary['emojiFrequency']))
        ->favourite_emoji->toBe($gary['favouriteEmoji'])
        ->casing->toBe(PersonaCasing::from($gary['casing']))
        ->typos->toBe(PersonaTypos::from($gary['typos']))
        ->temperament->toBe(PersonaTemperament::from($gary['temperament']))
        ->activity->toBe(PersonaActivity::from($gary['activity']))
        // Still there for the generators that read it, until they stop.
        ->character->toBe('Corny.')
        ->short_description->toBe('Old one-liner');

    expect(PersonaProfile::query()->where('user_id', $ownMade->id)->firstOrFail())
        ->languages->toBe(['en'])
        ->favourite_emoji->toBe([])
        ->emoji_frequency->toBe(PersonaEmojiFrequency::Frequent)
        ->casing->toBe(PersonaCasing::Normal)
        ->typos->toBe(PersonaTypos::None)
        ->temperament->toBe(PersonaTemperament::Mixed)
        ->activity->toBe(PersonaActivity::Occasional)
        ->character->toBe('Calm.');

    expect($greeter['casing'])->not->toBe('normal')
        ->and(PersonaProfile::query()->where('user_id', $member->id)->firstOrFail())
        ->casing->toBe(PersonaCasing::Normal)
        ->favourite_emoji->toBe([]);

    // The English set imported again finds the persona it describes here already.
    $plan = app(ImportPersonasAction::class)->plan(app(PersonaFileReader::class)->read(resource_path('studio/personas/tits-guru/en.json')));

    expect(array_map(fn ($persona): ?string => $persona->username, $plan->unchanged))->toBe([$gary['username']])
        ->and($plan->conflicts)->toBe([$greeter['username'] => 'An account that is not a persona has this username.'])
        ->and(count($plan->new))->toBe($set->count() - 2);
});

it('puts the reply settings back and takes the languages and habits off again', function () {
    $persona = PersonaProfile::factory()->create(['languages' => ['ru']])->user;

    personaLanguagesMigration()->down();

    expect(Schema::hasColumns('persona_profiles', ['engagement', 'max_replies_per_day']))->toBeTrue()
        ->and(collect(['languages', 'favourite_emoji', 'casing', 'typos', 'temperament', 'activity'])->filter(fn (string $column): bool => Schema::hasColumn('persona_profiles', $column))->all())->toBe([])
        ->and(DB::table('persona_profiles')->where('user_id', $persona->id)->first(['engagement', 'max_replies_per_day']))
        ->engagement->toBe('off')
        ->max_replies_per_day->toEqual(0);

    personaLanguagesMigration()->up();

    expect(PersonaProfile::query()->where('user_id', $persona->id)->value('languages'))->toBe(['en']);
});
