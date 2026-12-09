<?php

use App\Enums\UserStatus;
use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\PersonaProfile;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use Illuminate\Support\Carbon;

/**
 * The Personas list: only living Personas, the status and a language they
 * write in narrowing it, a literal search over the username and the names
 * and an exact one over the language codes, the header's figures, what each
 * has done on the site, and an order that keeps every Persona in its place
 * across pages.
 */
function personasPage(string $search = '', ?UserStatus $status = null, ?string $language = null, int $page = 1): array
{
    return app(PersonasQuery::class)->paginate($search, $status, $language, $page)->pluck('id')->all();
}

/**
 * A Persona whose searched fields say only what the test gives them: the
 * factory's random names and text could hold any word a search looks for.
 */
function listedPersona(array $account = [], array $profile = []): User
{
    $account = ['username' => 'persona_'.fake()->unique()->numerify('######'), 'name' => 'Plain Persona', 'display_name' => 'Plain Persona', ...$account];

    return PersonaProfile::factory()
        ->for(User::factory()->persona()->state($account), 'user')
        ->create(['languages' => ['en'], ...$profile])
        ->user;
}

it('lists living personas only, newest first', function () {
    $older = listedPersona(['created_at' => now()->subDays(2)]);
    $newer = listedPersona(['created_at' => now()->subDay()]);
    $banned = listedPersona(['status' => UserStatus::Banned, 'created_at' => now()->subHours(2)]);
    User::factory()->persona()->tombstoned()->create();
    User::factory()->create();
    User::factory()->admin()->create();

    expect(personasPage())->toBe([$banned->id, $newer->id, $older->id]);
});

it('narrows by status and by a language a persona writes in, whichever place it has', function () {
    $english = listedPersona([], ['languages' => [config('locales.default')]]);
    $limitedRussian = listedPersona(['status' => UserStatus::Limited], ['languages' => ['ru', config('locales.default')]]);
    $shadowbannedGerman = listedPersona(['status' => UserStatus::Shadowbanned], ['languages' => ['de']]);
    User::factory()->persona()->create();

    expect(personasPage(status: UserStatus::Limited))->toBe([$limitedRussian->id])
        ->and(personasPage(status: UserStatus::Shadowbanned))->toBe([$shadowbannedGerman->id])
        ->and(personasPage(language: 'ru'))->toBe([$limitedRussian->id])
        ->and(personasPage(language: config('locales.default')))->toEqualCanonicalizing([$english->id, $limitedRussian->id])
        ->and(personasPage(language: 'fr'))->toBe([])
        ->and(personasPage(status: UserStatus::Active, language: 'de'))->toBe([]);
});

it('searches the username and the names, literally and in any case, and the language codes exactly', function () {
    $byUsername = listedPersona(['username' => 'night_owl']);
    $byName = listedPersona(['name' => 'Gregor Samsa', 'display_name' => 'Gregor Samsa']);
    [$first, $second, $third] = supportedLocales();
    $one = listedPersona(['username' => 'sasha_k'], ['languages' => [$second]]);
    $bilingual = listedPersona(['username' => 'piotr_w'], ['languages' => [$third, $second]]);
    listedPersona(['username' => 'unrelated'], ['languages' => [$first]]);

    expect(personasPage('NIGHT'))->toBe([$byUsername->id])
        ->and(personasPage('@night_owl'))->toBe([$byUsername->id])
        ->and(personasPage('samsa'))->toBe([$byName->id])
        ->and(personasPage(mb_strtoupper($second)))->toEqualCanonicalizing([$one->id, $bilingual->id])
        ->and(personasPage($third))->toBe([$bilingual->id])
        ->and(personasPage('night%'))->toBe([])
        ->and(personasPage('n_ght'))->toBe([]);
});

it('does not search what Content Studio keeps besides, nor anyone who is no persona', function () {
    listedPersona([], ['favourite_emoji' => ['🦘'], 'temperament' => 'horny']);
    User::factory()->create(['username' => 'hidden_member']);

    expect(personasPage('hidden'))->toBe([])
        ->and(personasPage('horny'))->toBe([])
        ->and(personasPage('🦘'))->toBe([]);
});

it('counts every persona and those that posted, commented or voted today, and how many write in each language', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    [$first, $second] = supportedLocales();
    $commented = listedPersona([], ['languages' => [$second, $first]]);
    $votedYesterday = listedPersona([], ['languages' => [$first]]);
    $votedAtDawn = listedPersona(['status' => UserStatus::Limited], ['languages' => ['de', $second]]);
    // Seen on the site today, which a Persona never is, but done nothing.
    User::factory()->persona()->create(['last_seen_at' => now()->subMinute()]);
    $gone = PersonaProfile::factory()->for(User::factory()->persona()->tombstoned(), 'user')->create(['languages' => ['fr']])->user;
    Comment::factory()->for($commented)->create(['created_at' => now()->subHour()]);
    PostVote::factory()->create(['user_id' => $votedYesterday->id, 'created_at' => now()->subDay()]);
    CommentVote::factory()->create(['user_id' => $votedAtDawn->id, 'created_at' => now()->startOfDay()]);
    Post::factory()->for($gone)->create(['created_at' => now()->subMinute()]);
    Post::factory()->for(User::factory()->create())->create(['created_at' => now()->subMinute()]);

    expect(app(PersonasQuery::class)->stats())->toBe(['total' => 4, 'activeToday' => 2])
        ->and(app(PersonasQuery::class)->count())->toBe(4)
        // In the order the site lists its languages, whichever a persona writes first.
        ->and(app(PersonasQuery::class)->languages())->toBe([$first => 2, $second => 2, 'de' => 1]);
});

it('says what each persona has done — its posts, its comments and the votes it cast on both — and when it last did any of it', function () {
    Carbon::setTestNow('2026-12-08 15:00:00');
    $busy = listedPersona(['last_seen_at' => now()->subYear()]);
    $voter = listedPersona();
    $idle = listedPersona(['last_seen_at' => now()]);
    Post::factory()->count(2)->for($busy)->create(['created_at' => now()->subDays(3)]);
    Comment::factory()->count(3)->for($busy)->create(['created_at' => now()->subDays(2)]);
    PostVote::factory()->count(2)->create(['user_id' => $busy->id, 'created_at' => now()->subDays(5)]);
    CommentVote::factory()->create(['user_id' => $busy->id, 'created_at' => now()->subHours(6)]);
    PostVote::factory()->create(['user_id' => $voter->id, 'created_at' => now()->subMinutes(10)]);

    $rows = app(PersonasQuery::class)->paginate('', null, null, 1)->keyBy('id');

    expect($rows[$busy->id])
        ->posts_count->toBe(2)
        ->comments_count->toBe(3)
        ->post_votes_count->toBe(2)
        ->comment_votes_count->toBe(1)
        ->and(PersonasQuery::lastActivityOf($rows[$busy->id])?->toDateTimeString())->toBe('2026-12-08 09:00:00')
        ->and(PersonasQuery::lastActivityOf($rows[$voter->id])?->toDateTimeString())->toBe('2026-12-08 14:50:00')
        ->and($rows[$idle->id])
        ->posts_count->toBe(0)
        ->comments_count->toBe(0)
        // Its last visit is no activity: a Persona never signs in.
        ->and(PersonasQuery::lastActivityOf($rows[$idle->id]))->toBeNull();
});

it('keeps personas made at the same moment in their place across pages', function () {
    $personas = User::factory()->persona()->count(PersonasQuery::PER_PAGE + 5)->create(['created_at' => now()->subDay()->startOfSecond()]);
    $expected = $personas->pluck('id')->sortDesc()->values()->all();

    $first = personasPage();
    $second = personasPage(page: 2);

    expect($first)->toHaveCount(PersonasQuery::PER_PAGE)
        ->and(array_intersect($first, $second))->toBe([])
        ->and([...$first, ...$second])->toBe($expected);
});

it('offers living personas as a plan\'s author, searched as the list is, a few at a time', function () {
    $owl = listedPersona(['username' => 'night_owl', 'created_at' => now()->subDay()]);
    $limited = listedPersona(['username' => 'grumpy_max', 'status' => UserStatus::Limited]);
    User::factory()->persona()->tombstoned()->create(['username' => 'gone_owl']);
    User::factory()->create(['username' => 'owl_member']);
    User::factory()->admin()->create(['username' => 'owl_admin']);
    $query = app(PersonasQuery::class);

    expect($query->choices('', 10)->pluck('id')->all())->toBe([$limited->id, $owl->id])
        ->and($query->choices('owl', 10)->pluck('id')->all())->toBe([$owl->id])
        ->and($query->choices('', 1)->pluck('id')->all())->toBe([$limited->id])
        ->and($query->choices('', 10)->first()->relationLoaded('avatarAsset'))->toBeTrue();
});

it('offers a plan\'s author those who write its language first, newest first, then the others, a few at a time, each with its profile', function () {
    [$post, $other] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    $older = listedPersona(['username' => 'older_writer', 'created_at' => now()->subDays(3)], ['languages' => [$other, $post]]);
    $writer = listedPersona(['username' => 'newer_writer', 'created_at' => now()->subDays(2)], ['languages' => [$post]]);
    $newest = listedPersona(['username' => 'newest_other', 'created_at' => now()->subDay()], ['languages' => [$other]]);
    $restricted = listedPersona(['username' => 'restricted_other', 'status' => UserStatus::Limited], ['languages' => [config('locales.default')]]);
    $query = app(PersonasQuery::class);

    expect($query->choices('', 10, $post)->pluck('id')->all())->toBe([$writer->id, $older->id, $restricted->id, $newest->id])
        ->and($query->choices('', 3, $post)->pluck('id')->all())->toBe([$writer->id, $older->id, $restricted->id])
        ->and($query->choices('', 1, $post)->pluck('id')->all())->toBe([$writer->id])
        // The search narrows both parts.
        ->and($query->choices('newe', 10, $post)->pluck('id')->all())->toBe([$writer->id, $newest->id])
        // Of no language, newest first as ever.
        ->and($query->choices('', 10)->pluck('id')->all())->toBe([$restricted->id, $newest->id, $writer->id, $older->id])
        ->and($query->choices('', 10, $post)->every(fn (User $persona): bool => $persona->relationLoaded('personaProfile')))->toBeTrue();
});

it('lists the active personas that write a language, and every active one with those first — in an order of the caller\'s or at random', function () {
    [$post, $other] = array_values(array_diff(supportedLocales(), [config('locales.default')]));
    $writers = collect([[$post], [$other, $post], [$post]])->map(fn (array $languages): int => listedPersona([], ['languages' => $languages])->id)->sort()->values()->all();
    $others = collect([[$other], [config('locales.default')]])->map(fn (array $languages): int => listedPersona([], ['languages' => $languages])->id)->sort()->values()->all();
    listedPersona(['status' => UserStatus::Banned], ['languages' => [$post]]);
    $profileless = User::factory()->persona()->create()->id;
    $others = [...$others, $profileless];
    $query = app(PersonasQuery::class);
    $descending = fn (array $ids): array => collect($ids)->sortDesc()->values()->all();

    expect($query->activeIdsWriting($post))->toBe($writers)
        ->and($query->activeIdsWritingFirst($post, $descending))->toBe([...array_reverse($writers), ...array_reverse($others)])
        ->and(array_slice($query->activeIdsWritingFirst($post), 0, 3))->toEqualCanonicalizing($writers)
        ->and(array_slice($query->activeIdsWritingFirst($post), 3))->toEqualCanonicalizing($others)
        // Of a language nobody writes, or none at all, every active one.
        ->and($query->activeIdsWritingFirst('xx', $descending))->toBe($descending([...$writers, ...$others]))
        ->and($query->activeIdsWritingFirst(null))->toEqualCanonicalizing([...$writers, ...$others])
        ->and($query->writes($writers[1], $post))->toBeTrue()
        ->and($query->writes($others[0], $post))->toBeFalse()
        ->and($query->writes($profileless, $post))->toBeFalse();
});

it('offers the active personas who write a plan\'s language first for a new choice, then the others, a few at a time', function () {
    $language = collect(supportedLocales())->first(fn (string $code): bool => $code !== config('locales.default'));
    $writer = listedPersona(['username' => 'older_writer', 'created_at' => now()->subDays(2)], ['languages' => [$language]]);
    $other = listedPersona(['username' => 'newer_other', 'created_at' => now()->subDay()], ['languages' => [config('locales.default')]]);
    listedPersona(['username' => 'limited_writer', 'status' => UserStatus::Limited], ['languages' => [$language]]);
    $query = app(PersonasQuery::class);

    expect($query->activeChoices('', 10, $language)->pluck('id')->all())->toBe([$writer->id, $other->id])
        ->and($query->activeChoices('', 1, $language)->pluck('id')->all())->toBe([$writer->id])
        ->and($query->activeChoices('', 10)->pluck('id')->all())->toBe([$other->id, $writer->id])
        ->and($query->activeChoices('', 10, $language)->every(fn (User $persona): bool => $persona->relationLoaded('personaProfile')))->toBeTrue();
});

it('puts the persona searched for by its exact username first, whatever it writes, ahead of the cohort a language code search also finds', function (string $method) {
    // A language code no listed persona's names hold besides the usernames given here.
    $code = collect(supportedLocales())->first(fn (string $code): bool => $code !== config('locales.default') && ! str_contains('plain persona', $code));
    $named = listedPersona(['username' => $code, 'created_at' => now()->subDays(5)], ['languages' => [config('locales.default')]]);
    $writers = collect(range(1, 3))->map(fn (int $i): int => listedPersona(['username' => "{$code}_writer_{$i}", 'created_at' => now()->subDays(4 - $i)], ['languages' => [$code]])->id)->all();
    $other = listedPersona(['username' => "{$code}_other"], ['languages' => [config('locales.default')]]);
    $query = app(PersonasQuery::class);

    // As many of the cohort as the limit would push it out: it leads all the same, `@` and case as typed.
    expect($query->{$method}('@'.strtoupper($code), 2, $code)->pluck('id')->all())->toBe([$named->id, $writers[2]])
        ->and($query->{$method}($code, 10, $code)->pluck('id')->all())->toBe([$named->id, $writers[2], $writers[1], $writers[0], $other->id])
        ->and($query->{$method}($code, 1, $code)->pluck('id')->all())->toBe([$named->id])
        // An ordinary search: the cohort first, as ever, and nobody twice.
        ->and($query->{$method}($code.'_', 10, $code)->pluck('id')->all())->toBe([$writers[2], $writers[1], $writers[0], $other->id])
        ->and($query->{$method}("{$code}_other", 10, $code)->pluck('id')->all())->toBe([$other->id]);
})->with(['choices', 'activeChoices']);

it('draws one active persona at random, of those who write a language when given one, none of those left out', function () {
    $language = collect(supportedLocales())->first(fn (string $code): bool => $code !== config('locales.default'));
    $writers = collect(range(1, 3))->map(fn (): int => listedPersona([], ['languages' => [config('locales.default'), $language]])->id)->all();
    $other = listedPersona([], ['languages' => [config('locales.default')]])->id;
    listedPersona(['status' => UserStatus::Banned], ['languages' => [$language]]);
    $query = app(PersonasQuery::class);
    $drawn = collect(range(1, 30))->map(fn (): ?int => $query->randomActiveId($language, [$writers[0]]));

    expect(array_diff($drawn->unique()->all(), array_slice($writers, 1)))->toBe([])
        ->and($drawn->unique())->toHaveCount(2)
        ->and($query->randomActiveId($language, $writers))->toBeNull()
        ->and($query->randomActiveId(null, $writers))->toBe($other)
        ->and($query->randomActiveId(null, [...$writers, $other]))->toBeNull();
});

it('offers only active personas to a discussion\'s team, counted', function () {
    $owl = listedPersona(['username' => 'night_owl', 'created_at' => now()->subDay()]);
    $lark = listedPersona(['username' => 'early_lark']);
    $restricted = collect([UserStatus::Limited, UserStatus::Banned, UserStatus::Shadowbanned])
        ->map(fn (UserStatus $status) => listedPersona(['username' => 'owl_'.$status->value, 'status' => $status]));
    User::factory()->persona()->tombstoned()->create(['username' => 'gone_owl']);
    User::factory()->create(['username' => 'owl_member']);
    $query = app(PersonasQuery::class);

    expect($query->activeChoices('', 10)->pluck('id')->all())->toBe([$lark->id, $owl->id])
        ->and($query->activeChoices('owl', 10)->pluck('id')->all())->toBe([$owl->id])
        ->and($query->activeChoices('', 1)->pluck('id')->all())->toBe([$lark->id])
        ->and($query->activeCount())->toBe(2)
        ->and($query->activeIds())->toBe(collect([$owl->id, $lark->id])->sort()->values()->all())
        ->and($query->active($owl->id)?->id)->toBe($owl->id)
        ->and($restricted->map(fn (User $persona) => $query->active($persona->id))->filter()->all())->toBe([])
        // A restricted one is still a living one: a plan's author, or a comment's kept.
        ->and($query->choosable($restricted->first()->id)?->id)->toBe($restricted->first()->id);
});

it('finds a persona by id only while it is a living one', function () {
    $owl = listedPersona();
    $gone = User::factory()->persona()->tombstoned()->create();
    $member = User::factory()->create();
    $query = app(PersonasQuery::class);

    expect($query->choosable($owl->id)?->id)->toBe($owl->id)
        ->and($query->choosable($gone->id))->toBeNull()
        ->and($query->choosable($member->id))->toBeNull()
        ->and($query->choosable(2_000_000_000))->toBeNull();
});
