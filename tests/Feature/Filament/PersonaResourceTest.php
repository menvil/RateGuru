<?php

use App\Actions\Personas\SetPersonaAvatarAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Data\Personas\PersonaData;
use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\Personas\Pages\ListPersonas;
use App\Filament\Resources\Personas\PersonaResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\AdminNavigationGroup;
use App\Livewire\Admin\GlobalSearch;
use App\Livewire\Admin\PersonaEditor;
use App\Models\Comment;
use App\Models\MediaAsset;
use App\Models\PersonaProfile;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Personas\PersonasQuery;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\GdImageIngestor;
use App\Services\Media\ImageIngestor;
use App\Services\Media\ImageIngestPolicy;
use App\Services\Media\ImageInput;
use App\Services\Media\MediaStorage;
use App\Services\Media\NormalizedImage;
use App\Support\Profile\ProfileValidationRules;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * The Personas in Admin v2, the last tab of the Users area: who may open
 * them, the list and what narrows it, a new Persona and one Persona's editor
 * — its languages and habits — in the drawer over the list, saved from its
 * footer — refusing a draft drawn before somebody else's save — and the ways
 * in from the old addresses, Users and the global search.
 */
function studioPersona(array $account = [], array $profile = []): User
{
    return PersonaProfile::factory()
        ->for(User::factory()->persona()->state($account), 'user')
        ->create($profile)
        ->user;
}

it('sits right after Users in the Moderation section, with the list, a new persona and a persona\'s editor', function () {
    expect(PersonaResource::getNavigationGroup())->toBe(AdminNavigationGroup::MODERATION)
        ->and(PersonaResource::getNavigationSort())->toBeGreaterThan(UserResource::getNavigationSort())
        ->and(PersonaResource::getNavigationLabel())->toBe('Personas')
        ->and(array_keys(PersonaResource::getPages()))->toBe(['index', 'create', 'edit'])
        ->and(PersonaResource::getUrl('index'))->toEndWith('/admin/personas');
});

it('opens the list for an active administrator, and for nobody else, the old addresses leading to its drawer', function (Closure $user, int $status) {
    $persona = studioPersona();
    $this->actingAs($user());

    $this->get(PersonaResource::getUrl('index'))->assertStatus($status);

    if ($status === 200) {
        $this->get(PersonaResource::getUrl('create'))->assertRedirect(ListPersonas::getUrl(['persona' => 'new']));
        $this->get(PersonaResource::getUrl('edit', ['record' => $persona]))->assertRedirect(ListPersonas::getUrl(['persona' => $persona->id]));

        return;
    }

    $this->get(PersonaResource::getUrl('create'))->assertStatus($status);
    $this->get(PersonaResource::getUrl('edit', ['record' => $persona]))->assertStatus($status);
    Livewire::test(PersonaEditor::class)->assertForbidden();
})->with([
    'an administrator' => [fn () => User::factory()->admin()->create(), 200],
    'a moderator' => [fn () => User::factory()->moderator()->create(), 403],
    'a member' => [fn () => User::factory()->create(), 403],
    'a banned administrator' => [fn () => User::factory()->admin()->banned()->create(), 403],
]);

it('lets a moderator reach no persona page, nor save through Livewire on one opened before', function () {
    $persona = studioPersona(['name' => 'Kept', 'display_name' => 'Kept']);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $page = Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])->set('displayName', 'Taken over');

    // The same session, demoted since the page was drawn.
    $admin->forceFill(['role' => UserRole::Moderator])->save();

    $page->call('save')->assertForbidden();

    expect($persona->fresh()->display_name)->toBe('Kept');
});

it('draws the list in Admin v2, every column read on the server', function () {
    $this->actingAs(User::factory()->admin()->create());
    [$first, $second] = supportedLocales();
    $persona = studioPersona(
        ['username' => 'night_owl', 'name' => 'Night Owl', 'display_name' => 'Night Owl', 'status' => UserStatus::Limited],
        ['languages' => [$second, $first], 'temperament' => PersonaTemperament::Horny],
    );
    Post::factory()->count(2)->for($persona)->create(['created_at' => '2026-12-05 10:00:00']);
    Comment::factory()->count(3)->for($persona)->create(['created_at' => '2026-12-07 21:15:00']);
    PostVote::factory()->count(4)->create(['user_id' => $persona->id, 'created_at' => '2026-12-06 08:00:00']);
    // Its answers to posts' questions count as votes, the latest its last activity.
    RatingVote::factory()->count(2)->create(['user_id' => $persona->id, 'created_at' => '2026-12-07 22:40:00']);

    expect($this->get(PersonaResource::getUrl('index'))->assertOk()->getContent())
        ->toContain('<h1 id="rg-admin-personas-title" class="rg-admin-page-header__title">Personas</h1>')
        ->toContain('Night Owl')
        ->toContain('Create persona')
        ->toContain('Languages covered')
        ->toContain('Last active')
        ->not->toContain('Max a day')
        ->not->toContain('fi-ta-table');

    // A persona has no engagement settings any more: the word is the sidebar's section of that name alone.
    expect(Str::after($this->get(PersonaResource::getUrl('index'))->getContent(), 'class="rg-admin rg-admin-screen'))->not->toContain('Engagement');

    expect(listedRow(Livewire::test(ListPersonas::class), $persona))->toMatchArray([
        'name' => 'Night Owl',
        'username' => 'night_owl',
        'languages' => [$second, $first],
        'languageNames' => config("locales.supported.{$second}.label").', '.config("locales.supported.{$first}.label"),
        'status' => ['label' => 'Limited', 'tone' => 'warning', 'dot' => false],
        'posts' => 2,
        'comments' => 3,
        'votes' => 6,
        'lastActive' => '07 Dec 2026, 22:40',
        'avatar' => null,
        'editUrl' => ListPersonas::getUrl(['persona' => $persona->id]),
        'profileUrl' => route('profile.show', ['username' => 'night_owl']),
        'usersUrl' => ListUsers::getUrl(['user' => $persona->id]),
    ]);
});

it('shows only figures it can count now: the personas, the languages they cover and those active today', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    $this->actingAs(User::factory()->admin()->create());
    [$first, $second] = supportedLocales();
    $today = studioPersona([], ['languages' => [$second, $first]]);
    $yesterday = studioPersona(['status' => UserStatus::Banned], ['languages' => [$first]]);
    Post::factory()->for($today)->create(['created_at' => now()->subHour()]);
    Comment::factory()->for($yesterday)->create(['created_at' => now()->subDay()]);
    // One that only answered a post's question today is active today too.
    $answered = studioPersona([], ['languages' => [$first]]);
    RatingVote::factory()->create(['user_id' => $answered->id, 'created_at' => now()->subMinutes(5)]);

    Livewire::test(ListPersonas::class)
        ->assertViewHas('stats', ['total' => '3', 'languages' => '2', 'activeToday' => '2'])
        ->assertDontSee('Replies on')
        ->assertDontSee('Plans');
});

it('offers the languages its personas write in as a filter, each with how many write it', function () {
    $this->actingAs(User::factory()->admin()->create());
    [$first, $second] = supportedLocales();
    studioPersona([], ['languages' => [$second, $first]]);
    studioPersona([], ['languages' => [$second]]);

    $options = Livewire::test(ListPersonas::class)->viewData('languageOptions');

    // In the order the site lists its languages, whichever a persona writes first.
    expect($options)->toBe([
        ['value' => '', 'label' => 'All languages', 'trigger' => 'All'],
        ['value' => $first, 'label' => config("locales.supported.{$first}.label")." ({$first})", 'trigger' => $first, 'count' => '1'],
        ['value' => $second, 'label' => config("locales.supported.{$second}.label")." ({$second})", 'trigger' => $second, 'count' => '2'],
    ]);

    Livewire::withQueryParams(['language' => $second])->test(ListPersonas::class)
        ->assertSeeHtml("Remove filter Language: {$second}");
});

it('narrows by search, status and language, kept in the address', function () {
    $this->actingAs(User::factory()->admin()->create());
    $owl = studioPersona(['username' => 'night_owl', 'name' => 'Night Owl', 'display_name' => 'Night Owl'], ['languages' => ['de', config('locales.default')]]);
    $limited = studioPersona(['status' => UserStatus::Limited, 'username' => 'grumpy_max', 'name' => 'Grumpy Max', 'display_name' => 'Grumpy Max'], ['languages' => [config('locales.default')]]);

    $page = Livewire::withQueryParams(['status' => 'limited'])->test(ListPersonas::class);

    expect(collect($page->viewData('rows'))->pluck('id')->all())->toBe([$limited->id]);

    $page->set('status', '')->set('language', 'de');
    expect(collect($page->viewData('rows'))->pluck('id')->all())->toBe([$owl->id]);

    $page->set('language', '')->set('q', 'grumpy');
    expect(collect($page->viewData('rows'))->pluck('id')->all())->toBe([$limited->id]);

    // A language code finds every persona that writes it.
    $page->set('q', 'DE');
    expect(collect($page->viewData('rows'))->pluck('id')->all())->toBe([$owl->id]);

    $page->call('clearFilters');
    expect(collect($page->viewData('rows'))->pluck('id')->all())->toEqualCanonicalizing([$owl->id, $limited->id]);
});

it('drops what a link puts in the address that the list does not offer', function (array $query) {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona();

    $page = Livewire::withQueryParams($query)->test(ListPersonas::class)->assertOk();

    expect($page->get('status'))->toBe('')
        ->and($page->get('language'))->toBe('')
        ->and($page->get('pageNumber'))->toBe(1)
        ->and(collect($page->viewData('rows'))->pluck('id')->all())->toBe([$persona->id]);
})->with([
    'a deleted status' => [['status' => 'deleted']],
    'an unknown status' => [['status' => 'sleeping']],
    'a language the site does not have' => [['language' => 'xx']],
    'a language no persona writes' => [['language' => 'fr']],
    'a language as a list' => [['language' => ['en']]],
    'a status as a list' => [['status' => ['active']]],
    'a page that is no number' => [['page' => 'last']],
]);

it('pages 25 at a time', function () {
    $this->actingAs(User::factory()->admin()->create());
    User::factory()->persona()->count(PersonasQuery::PER_PAGE + 2)->create();

    $page = Livewire::test(ListPersonas::class);

    expect($page->viewData('rows'))->toHaveCount(PersonasQuery::PER_PAGE);

    $page->call('goToPage', 2);
    expect($page->viewData('rows'))->toHaveCount(2);
});

it('shows the last page for a page past the end', function () {
    $this->actingAs(User::factory()->admin()->create());
    User::factory()->persona()->count(PersonasQuery::PER_PAGE + 2)->create();

    $page = Livewire::withQueryParams(['page' => 99])->test(ListPersonas::class);

    expect($page->viewData('rows'))->toHaveCount(2)
        ->and($page->viewData('paginator')->currentPage())->toBe(2)
        ->and($page->get('pageNumber'))->toBe(2);

    $page->assertSee('27 personas')->assertDontSee('No personas match');
});

it('moves back to the last page left when personas go after the list was drawn', function () {
    $this->actingAs(User::factory()->admin()->create());
    $personas = User::factory()->persona()->count(PersonasQuery::PER_PAGE + 2)->create();

    $page = Livewire::withQueryParams(['page' => 2])->test(ListPersonas::class);
    expect($page->viewData('rows'))->toHaveCount(2);

    $personas->take(3)->each(fn (User $persona) => app(AnonymizeUserAccountAction::class)->execute($persona));
    $page->call('$refresh');

    expect($page->viewData('rows'))->toHaveCount(PersonasQuery::PER_PAGE - 1)
        ->and($page->viewData('paginator')->currentPage())->toBe(1)
        ->and($page->get('pageNumber'))->toBe(1);

    // Every one gone: the section is empty, on its first page.
    $personas->skip(3)->each(fn (User $persona) => app(AnonymizeUserAccountAction::class)->execute($persona));
    $page->call('goToPage', 2)->assertSee('No personas yet');

    expect($page->get('pageNumber'))->toBe(1);
});

it('tells an empty section from an empty search', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ListPersonas::class)
        ->assertSee('No personas yet')
        ->assertSeeHtml('wire:click="createPersona"');

    studioPersona();

    Livewire::withQueryParams(['q' => 'nobody-like-this'])->test(ListPersonas::class)
        ->assertSee('No personas match')
        ->assertSee('Clear filters');
});

it('opens a new persona in the drawer over the list, from Create persona in the top bar, with the address saying so', function () {
    $this->actingAs(User::factory()->admin()->create());

    expect($this->get(PersonaResource::getUrl('index'))->assertOk()->getContent())
        ->toContain("\$dispatch('create-persona')")
        ->not->toContain('id="rg-admin-persona-editor"');

    Livewire::test(ListPersonas::class)
        ->dispatch('create-persona')
        ->assertSet('editing', 'new')
        ->assertSeeLivewire(PersonaEditor::class)
        ->dispatch('close-persona')
        ->assertSet('editing', '')
        ->assertDontSeeLivewire(PersonaEditor::class);

    expect($this->get(ListPersonas::getUrl(['persona' => 'new']))->assertOk()->getContent())
        ->toContain('id="rg-admin-persona-editor"')
        ->toContain('rg-admin-drawer--editor')
        ->toContain('New persona')
        ->toContain('Create persona')
        ->toContain('Languages')
        ->toContain('Writes in')
        ->toContain('Habits')
        ->toContain('Favourite emoji')
        ->toContain('Temperament')
        ->not->toContain('Short description')
        ->not->toContain('Speech style')
        ->not->toContain('Never writes about')
        ->not->toContain('Max replies a day')
        ->not->toContain('City')
        ->not->toContain('Country')
        ->not->toContain('Generate avatar')
        ->not->toContain('Try it')
        ->not->toContain('Active from');

    expect(Str::after($this->get(ListPersonas::getUrl(['persona' => 'new']))->getContent(), 'class="rg-admin rg-admin-screen'))->not->toContain('Engagement');
});

it('creates a persona from the drawer, which then closes on the list showing it', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    Livewire::test(PersonaEditor::class)
        ->set('displayName', 'Night Owl')
        ->set('username', 'night_owl')
        ->set('bio', 'Up late.')
        ->assertSet('languages', ['en'])
        ->call('addLanguage', 'ru')
        ->call('makePrimaryLanguage', 'ru')
        ->set('emojiFrequency', 'occasional')
        ->set('favouriteEmoji', '🦉,🌙')
        ->set('casing', 'lower')
        ->set('typos', 'some')
        ->set('temperament', 'horny')
        ->set('activity', 'regular')
        ->set('photo', UploadedFile::fake()->image('owl.jpg', 300, 300))
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->assertDispatched('persona-saved', message: 'Night Owl created');

    $persona = User::query()->where('username', 'night_owl')->firstOrFail();

    expect($persona)
        ->role->toBe(UserRole::Persona)
        ->status->toBe(UserStatus::Active)
        ->display_name->toBe('Night Owl')
        ->bio->toBe('Up late.')
        ->and($persona->personaProfile)
        ->languages->toBe(['ru', config('locales.default')])
        ->emoji_frequency->toBe(PersonaEmojiFrequency::Occasional)
        ->favourite_emoji->toBe(['🦉', '🌙'])
        ->casing->toBe(PersonaCasing::Lower)
        ->typos->toBe(PersonaTypos::Some)
        ->temperament->toBe(PersonaTemperament::Horny)
        ->activity->toBe(PersonaActivity::Regular)
        ->created_by_user_id->toBe($admin->id)
        ->and(MediaAsset::query()->findOrFail($persona->avatar_asset_id)->owner_user_id)->toBe($persona->id);

    Livewire::withQueryParams(['persona' => 'new'])->test(ListPersonas::class)
        ->dispatch('persona-saved', message: 'Night Owl created')
        ->assertSet('editing', '')
        ->assertDispatched('rg-admin-toast', message: 'Night Owl created', tone: 'success')
        ->assertSee('Night Owl');
});

it('opens the drawer again on a persona made without its photo, for the photo to be chosen again', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona();

    Livewire::test(ListPersonas::class)
        ->dispatch('persona-saved', message: 'Owl created, but its photo wasn’t saved. Choose it again.', tone: 'error', reopen: $persona->id)
        ->assertSet('editing', (string) $persona->id)
        ->assertDispatched('rg-admin-toast', message: 'Owl created, but its photo wasn’t saved. Choose it again.', tone: 'error');
});

it('opens a persona from its row in the drawer, and ignores an address with nothing it may open', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona();
    $member = User::factory()->create();

    Livewire::test(ListPersonas::class)
        ->call('editPersona', $persona->id)
        ->assertSet('editing', (string) $persona->id)
        ->assertSeeLivewire(PersonaEditor::class)
        ->call('editPersona', $member->id)
        ->assertSet('editing', '');

    Livewire::withQueryParams(['persona' => 'nobody'])->test(ListPersonas::class)->assertSet('editing', '');
});

it('makes one persona however often Save reaches the page', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(PersonaEditor::class)
        ->set('displayName', 'Only Once')
        ->call('save')
        ->call('save')
        ->call('save');

    expect(User::query()->where('role', UserRole::Persona)->count())->toBe(1);
});

it('says what is wrong by each field, creating nothing', function () {
    $this->actingAs(User::factory()->admin()->create());
    User::factory()->create(['username' => 'taken_name']);

    Livewire::test(PersonaEditor::class)
        ->set('displayName', '')
        ->set('username', 'Not Valid')
        ->call('removeLanguage', 'en')
        ->set('favouriteEmoji', '🙈 lol')
        ->call('save')
        ->assertHasErrors(['displayName' => 'required', 'username' => 'regex', 'languages' => 'required', 'favouriteEmoji.1'])
        ->assertSee('Enter a display name.')
        ->assertSee('Use lowercase letters, numbers and underscores.')
        ->assertSee('Choose at least one language it writes in.')
        ->assertSee('Enter emoji only, with a space between them.')
        ->set('displayName', 'Taken')
        ->set('username', 'taken_name')
        ->call('addLanguage', 'en')
        ->set('favouriteEmoji', '🙈')
        ->call('save')
        ->assertHasErrors(['username' => 'unique'])
        ->assertNoRedirect();

    expect(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse();
});

it('checks a new persona as it will be stored, so spaces around a name, a username or an emoji refuse nothing', function () {
    $this->actingAs(User::factory()->admin()->create());
    $name = str_repeat('Owl ', 20);

    Livewire::test(PersonaEditor::class)
        ->set('displayName', '  '.str_replace(' ', '   ', $name))
        ->set('username', ' night_owl ')
        ->set('bio', '  '.str_repeat('b', ProfileValidationRules::BIO_LIMIT).'  ')
        ->set('favouriteEmoji', ' 🦉  🦉, 😮‍💨 ')
        ->call('save')
        ->assertHasNoErrors();

    $persona = User::query()->where('username', 'night_owl')->firstOrFail();

    expect($persona)
        ->display_name->toBe(trim($name))
        ->bio->toBe(str_repeat('b', ProfileValidationRules::BIO_LIMIT))
        ->and($persona->personaProfile)
        ->languages->toBe(['en'])
        ->favourite_emoji->toBe(['🦉', '😮‍💨']);
});

it('adds, orders and takes off the languages a persona writes in, at most five', function () {
    $this->actingAs(User::factory()->admin()->create());
    [$first, $second, $third, $fourth, $fifth, $sixth] = supportedLocales();
    $persona = studioPersona(['display_name' => 'Night Owl'], ['languages' => [$first]]);
    $search = mb_substr((string) config("locales.supported.{$second}.label"), 0, 4);

    $page = Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('languageSearch', $search)
        ->assertViewHas('languageChoices', fn (array $choices): bool => in_array($second, array_column($choices['offered'], 'code'), true))
        ->call('addLanguage', $second)
        ->assertSet('languageSearch', '')
        ->call('addLanguage', $second)
        ->call('addLanguage', 'xx')
        ->assertSet('languages', [$first, $second])
        ->call('makePrimaryLanguage', $second)
        ->assertSet('languages', [$second, $first])
        ->call('addLanguage', $third)
        ->call('addLanguage', $fourth)
        ->call('addLanguage', $fifth)
        ->call('addLanguage', $sixth)
        ->assertSet('languages', [$second, $first, $third, $fourth, $fifth])
        ->assertViewHas('languageChoices', fn (array $choices): bool => $choices['full'])
        ->call('removeLanguage', $first)
        ->call('removeLanguage', $fourth)
        ->call('removeLanguage', $fifth)
        ->call('save')
        ->assertHasNoErrors();

    expect($persona->fresh()->personaProfile->languages)->toBe([$second, $third])
        ->and($page->get('saved')['languages'])->toBe("{$second},{$third}");
});

it('checks an edit as it will be stored, and refuses a language the site does not have whatever the request says', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['username' => 'night_owl', 'display_name' => 'Night Owl']);

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('displayName', ' Night   Owl ')
        ->set('username', ' night_owl ')
        ->set('favouriteEmoji', '👀,🔥')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('displayName', 'Night Owl')
        ->assertSet('username', 'night_owl')
        ->assertSet('favouriteEmoji', '👀 🔥');

    expect($persona->fresh()->personaProfile->favourite_emoji)->toBe(['👀', '🔥']);

    // What the actions would refuse is refused here too.
    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('languages', ['en', 'klingon'])
        ->set('favouriteEmoji', '🙈 👀 🔥 😏 💀 🥵 😍')
        ->call('save')
        ->assertHasErrors(['languages.1', 'favouriteEmoji' => 'max']);

    expect($persona->fresh()->personaProfile->languages)->toBe(['en']);
});

it('takes no role, status, address or trust from a request', function (string $property, mixed $value) {
    $this->actingAs(User::factory()->admin()->create());

    expect(fn () => Livewire::test(PersonaEditor::class)->set('displayName', 'Forged')->set($property, $value))
        ->toThrow(Exception::class);

    expect(User::query()->where('role', UserRole::Persona)->exists())->toBeFalse();
})->with([
    'a role' => ['role', 'admin'],
    'a status' => ['status', 'active'],
    'an address' => ['email', 'someone@example.com'],
    'trust' => ['trust_level', 99],
    'a password' => ['password', 'secret123'],
    'which persona it edits' => ['personaId', 1],
]);

it('saves nothing when the drawer is closed with Cancel', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['name' => 'Kept', 'display_name' => 'Kept'], ['temperament' => PersonaTemperament::Mixed]);

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('displayName', 'Changed')
        ->set('temperament', 'horny')
        ->assertSeeHtml('x-on:dismiss="$wire.dispatch(\'close-persona\')"');

    Livewire::withQueryParams(['persona' => $persona->id])->test(ListPersonas::class)
        ->dispatch('close-persona')
        ->assertSet('editing', '');

    expect($persona->fresh())->display_name->toBe('Kept')
        ->and($persona->fresh()->personaProfile->temperament)->toBe(PersonaTemperament::Mixed);
});

it('draws a persona\'s editor in the drawer, with Save persona in its footer and its account under the draft', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['username' => 'night_owl', 'name' => 'Night Owl', 'display_name' => 'Night Owl'], ['languages' => ['uk', config('locales.default')], 'favourite_emoji' => ['🦉']]);

    expect($this->get(ListPersonas::getUrl(['persona' => $persona->id]))->assertOk()->getContent())
        ->toContain('Edit Night Owl')
        ->toContain('Save persona')
        ->toContain('Ukrainian')
        ->toContain('Make primary')
        ->toContain('value="🦉"')
        ->toContain('href="'.route('profile.show', ['username' => 'night_owl']).'"')
        ->toContain('href="'.e(ListUsers::getUrl(['user' => $persona->id])).'"')
        ->toContain('Never signs in')
        // The rows stay under it.
        ->toContain('<h1 id="rg-admin-personas-title" class="rg-admin-page-header__title">Personas</h1>');
});

it('saves the editor, closing the drawer with the saved values drawn on the list', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['username' => 'old_name', 'name' => 'Old', 'display_name' => 'Old']);

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('displayName', 'New Name')
        ->set('username', 'new_name')
        ->set('typos', 'many')
        ->set('activity', 'regular')
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->assertDispatched('persona-saved', message: 'Changes to New Name saved')
        ->assertSet('saved.displayName', 'New Name')
        ->assertSet('saved.username', 'new_name');

    expect($persona->fresh())->display_name->toBe('New Name')->username->toBe('new_name')
        ->and($persona->fresh()->personaProfile)->typos->toBe(PersonaTypos::Many)->activity->toBe(PersonaActivity::Regular);

    $this->get('/u/new_name')->assertOk()->assertSee('New Name');
    $this->get('/u/old_name')->assertNotFound();
});

it('gives the persona a new photo with the rest of the draft, its own save no conflict with itself', function () {
    Storage::fake('public');
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['display_name' => 'Night Owl'], ['casing' => PersonaCasing::Normal]);

    $page = Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('casing', 'lower')
        ->set('photo', UploadedFile::fake()->image('new.jpg', 200, 200))
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('persona-saved', message: 'Changes to Night Owl saved')
        ->assertSet('stale', false)
        ->assertSet('photo', null);

    $persona->refresh();

    expect($persona->personaProfile->casing)->toBe(PersonaCasing::Lower)
        ->and(MediaAsset::query()->findOrFail($persona->avatar_asset_id)->owner_user_id)->toBe($persona->id)
        ->and($page->get('avatarAssetId'))->toBe($persona->avatar_asset_id);

    // Drawn again from what was saved, so the next photo is no conflict either.
    $page->set('photo', UploadedFile::fake()->image('newer.jpg', 200, 200))->call('save')->assertHasNoErrors();

    expect($persona->fresh()->avatar_asset_id)->not->toBe($persona->avatar_asset_id);
});

it('refuses a photo in a format the avatar ingest does not take before saving any of the draft', function () {
    Storage::fake('public');
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['display_name' => 'Night Owl'], ['casing' => PersonaCasing::Normal]);

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('casing', 'lower')
        ->set('photo', UploadedFile::fake()->image('owl.gif', 200, 200))
        ->call('save')
        ->assertHasErrors(['photo'])
        ->assertSee('Choose a JPEG, PNG or WebP image.');

    expect($persona->fresh()->personaProfile->casing)->toBe(PersonaCasing::Normal)
        ->and($persona->fresh()->avatar_asset_id)->toBeNull();
});

it('keeps the rest of the draft and says so by the photo when the photo cannot be stored', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['display_name' => 'Night Owl'], ['casing' => PersonaCasing::Normal]);
    $this->mock(MediaStorage::class, fn ($storage) => $storage->shouldReceive('storeNormalized')->andThrow(MediaStorageException::couldNotStore('public', 'avatars/x.jpg')));

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('casing', 'lower')
        ->set('photo', UploadedFile::fake()->image('owl.jpg', 200, 200))
        ->call('save')
        ->assertHasErrors(['photo'])
        ->assertSee('The photo couldn’t be stored. Try again in a moment.');

    expect($persona->fresh()->personaProfile->casing)->toBe(PersonaCasing::Lower)
        ->and($persona->fresh()->avatar_asset_id)->toBeNull();
});

it('refuses a photo alone chosen before somebody else\'s save, keeping their avatar and no file', function (Closure $meanwhile) {
    Storage::fake('public');
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['display_name' => 'Night Owl'], ['casing' => PersonaCasing::Normal]);

    $page = Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('photo', UploadedFile::fake()->image('mine.jpg', 200, 200));

    $meanwhile($persona);
    $theirs = $persona->fresh()->avatar_asset_id;
    $files = Storage::disk('public')->allFiles();
    $assets = MediaAsset::withTrashed()->count();

    $page->call('save')
        ->assertDispatched('rg-admin-toast', message: 'Someone saved this persona after you opened it, so nothing was saved.', tone: 'error')
        ->assertSet('stale', true);

    expect($persona->fresh()->avatar_asset_id)->toBe($theirs)
        ->and(MediaAsset::withTrashed()->count())->toBe($assets)
        ->and(Storage::disk('public')->allFiles())->toBe($files);

    $page->call('reload')->assertSet('stale', false)->assertSet('photo', null)->assertSet('avatarAssetId', $theirs);
})->with([
    'their profile' => [fn (User $persona) => PersonaProfile::query()->where('user_id', $persona->id)->update(['typos' => 'many'])],
    'their photo' => [fn (User $persona) => app(SetPersonaAvatarAction::class)->handle(User::factory()->admin()->create(), $persona, UploadedFile::fake()->image('theirs.jpg', 200, 200), PersonaData::of($persona, $persona->personaProfile)->fingerprint(), null)],
]);

it('keeps the changes but not the photo when somebody saves the persona in between, and says so', function () {
    Storage::fake('public');
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['display_name' => 'Night Owl'], ['casing' => PersonaCasing::Normal, 'typos' => PersonaTypos::None]);

    // Somebody else's save lands while the photo is being read: after this
    // page's changes were saved, before its photo is.
    app()->instance(ImageIngestor::class, new class($persona) implements ImageIngestor
    {
        public function __construct(private readonly User $persona) {}

        public function ingest(ImageInput $input, ImageIngestPolicy $policy): NormalizedImage
        {
            PersonaProfile::query()->where('user_id', $this->persona->id)->update(['typos' => 'some']);

            return app(GdImageIngestor::class)->ingest($input, $policy);
        }
    });

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('casing', 'lower')
        ->set('photo', UploadedFile::fake()->image('mine.jpg', 200, 200))
        ->call('save')
        ->assertDispatched('rg-admin-toast', message: 'Changes saved, but someone else saved this persona meanwhile, so the photo wasn’t.', tone: 'error')
        ->assertSet('stale', true)
        ->assertSet('casing', 'lower');

    expect($persona->fresh()->personaProfile)->casing->toBe(PersonaCasing::Lower)->typos->toBe(PersonaTypos::Some)
        ->and($persona->fresh()->avatar_asset_id)->toBeNull()
        ->and(MediaAsset::withTrashed()->exists())->toBeFalse()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('refuses a draft drawn before somebody else\'s save, and Reload draws what they saved', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['name' => 'Mine', 'display_name' => 'Mine'], ['temperament' => PersonaTemperament::Mixed]);

    $page = Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])->set('temperament', 'reserved');

    PersonaProfile::query()->where('user_id', $persona->id)->update(['temperament' => 'horny']);

    $page->call('save')
        ->assertDispatched('rg-admin-toast', message: 'Someone saved this persona after you opened it, so nothing was saved.', tone: 'error')
        ->assertSet('stale', true)
        ->assertSee('Someone saved this persona after you opened it.');

    expect($persona->fresh()->personaProfile->temperament)->toBe(PersonaTemperament::Horny);

    $page->call('reload')->assertSet('stale', false)->assertSet('temperament', 'horny');
});

it('saves nothing to a persona deleted since its editor was drawn, and says so', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona();

    $page = Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])->set('bio', 'Too late');

    User::query()->whereKey($persona->id)->update(['status' => UserStatus::Deleted]);

    $page->call('save')
        ->assertDispatched('rg-admin-toast', message: 'This persona can’t be edited any more, so nothing was saved.', tone: 'error')
        ->assertSet('gone', true);

    expect($persona->fresh()->bio)->not->toBe('Too late');
});

it('says what is wrong by each field on the editor, saving nothing', function () {
    $this->actingAs(User::factory()->admin()->create());
    User::factory()->create(['username' => 'taken_name']);
    $persona = studioPersona(['name' => 'Kept', 'display_name' => 'Kept']);

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('displayName', '')
        ->set('username', 'taken_name')
        ->set('temperament', 'shy')
        ->call('save')
        ->assertHasErrors(['displayName' => 'required', 'username' => 'unique', 'temperament']);

    expect($persona->fresh()->display_name)->toBe('Kept');
});

it('keeps a username older rules allowed when it is not changed', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['username' => 'old.style.name']);

    Livewire::test(PersonaEditor::class, ['personaId' => $persona->id])
        ->set('username', ' old.style.name ')
        ->set('bio', 'Saved anyway')
        ->call('save')
        ->assertHasNoErrors();

    expect($persona->fresh())->username->toBe('old.style.name')
        ->and($persona->fresh()->bio)->toBe('Saved anyway');
});

it('opens no editor for an account that is no persona, nor for a deleted one', function (Closure $account) {
    $this->actingAs(User::factory()->admin()->create());

    $this->get(PersonaResource::getUrl('edit', ['record' => $account()]))->assertNotFound();
})->with([
    'a member' => fn () => User::factory()->create(),
    'an administrator' => fn () => User::factory()->admin()->create(),
    'a deleted persona' => fn () => User::factory()->persona()->tombstoned()->create(),
]);

it('leads from a persona\'s drawer in Users to its editor', function () {
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona();

    expect($this->get(ListUsers::getUrl(['user' => $persona->id]))->assertOk()->getContent())
        ->toContain('href="'.e(ListPersonas::getUrl(['persona' => $persona->id])).'"')
        ->toContain('Edit in Content Studio');
});

it('leads an administrator\'s search result for a persona to its editor, and a member\'s to theirs', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->admin()->create());
    $persona = studioPersona(['username' => 'searchable_owl']);
    $member = User::factory()->create(['username' => 'searchable_member']);

    expect(UserResource::getGlobalSearchResultUrl($persona))->toBe(ListPersonas::getUrl(['persona' => $persona->id]))
        ->and(UserResource::getGlobalSearchResultUrl($member))->toBe(ListUsers::getUrl(['user' => $member->id]));

    Livewire::test(GlobalSearch::class)
        ->set('search', 'searchable_owl')
        ->assertSeeHtml('href="'.e(ListPersonas::getUrl(['persona' => $persona->id])).'"');
});

it('finds a moderator no persona, since the Users list they would open counts members only', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->moderator()->create());
    studioPersona(['username' => 'searchable_owl']);
    $member = User::factory()->create(['username' => 'searchable_member']);

    expect(UserResource::getGlobalSearchEloquentQuery()->pluck('id')->all())->toContain($member->id)
        ->and(UserResource::getGlobalSearchEloquentQuery()->where('username', 'searchable_owl')->exists())->toBeFalse();

    Livewire::test(GlobalSearch::class)
        ->set('search', 'searchable')
        ->assertSee('searchable_member')
        ->assertDontSee('searchable_owl');
});

it('draws the Users area\'s tabs over the list, Personas chosen, the members\' tabs leading back to Users', function () {
    $this->actingAs(User::factory()->admin()->create());
    studioPersona();
    studioPersona();
    User::factory()->count(3)->create();

    $tabs = collect(Livewire::test(ListPersonas::class)->viewData('tabs'))->keyBy('id');

    expect($tabs->keys()->all())->toBe(['all', 'active', 'limited', 'banned', 'shadowbanned', 'deleted', 'trusted', 'personas'])
        ->and($tabs['personas'])->toMatchArray(['label' => 'Personas', 'count' => '2', 'href' => PersonaResource::getUrl('index')])
        ->and($tabs['all']['count'])->toBe('4')
        ->and($tabs['banned']['href'])->toBe(UserResource::getUrl('index', ['status' => 'banned']))
        ->and($tabs['banned'])->not->toHaveKey('attributes');

    expect($this->get(PersonaResource::getUrl('index'))->getContent())
        ->toMatch('/\/admin\/personas" class="rg-admin-tab"\s+aria-current="page"\s*>\s*Personas.{0,200}?rg-admin-tab__count">2</s');
});
