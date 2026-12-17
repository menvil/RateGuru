<?php

use App\Filament\Pages\EngagementMedalPage;
use App\Filament\Pages\ProjectSettingsPage;
use App\Filament\Pages\PushNotificationsPage;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\RatingGroups\Pages\EditRatingGroup;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Models\Category;
use App\Models\EngagementCollection;
use App\Models\EngagementLadderStep;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\Tag;
use App\Models\User;
use App\Support\Settings\PresetSettingsBuilder;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\RepositoryTranslations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * The catalog is the one list of the project's translatable content: what
 * Languages counts and Translation Center edits. Each unit is read from the
 * database as it is now, carries the limits its editor enforces, and is known
 * by an id that survives renaming.
 */
function translationCatalog(): ProjectTranslationCatalog
{
    return app(ProjectTranslationCatalog::class);
}

/** @return array<string, ProjectTranslationUnit> every unit, by id */
function catalogUnits(): array
{
    return collect(translationCatalog()->units())->keyBy('id')->all();
}

/** @return array<string, ProjectTranslationUnit> one section's units, by id */
function catalogUnitsOf(ProjectContentSection $section): array
{
    return array_filter(catalogUnits(), fn (ProjectTranslationUnit $unit): bool => $unit->section === $section);
}

/** @return list<mixed> what an editor enforces on a unit: [max length, multiline] */
function unitLimits(ProjectTranslationUnit $unit): array
{
    return [$unit->maxLength, $unit->multiline];
}

// What is listed ----------------------------------------------------------------

it('lists every translatable project setting, with the limits of its editor', function () {
    [$target] = twoTranslatedLocales();
    ProjectSettings::factory()->create([...projectSettingsTranslationsIn([$target]), 'site_description' => 'About this site']);

    $units = catalogUnitsOf(ProjectContentSection::ProjectSettings);

    expect(array_keys($units))->toBe(array_map(fn (string $field): string => "project_settings:{$field}", PresetSettingsBuilder::TRANSLATABLE))
        ->and(array_map(unitLimits(...), $units))->toBe([
            'project_settings:site_name' => [120, false],
            'project_settings:site_tagline' => [180, false],
            'project_settings:site_description' => [2000, true],
            'project_settings:object_singular_name' => [80, false],
            'project_settings:object_plural_name' => [80, false],
            'project_settings:upload_cta_label' => [80, false],
            'project_settings:feed_title' => [120, false],
        ]);

    $tagline = $units['project_settings:site_tagline'];

    expect([$tagline->recordId, $tagline->parentId, $tagline->key, $tagline->label, $tagline->field, $tagline->reference])
        ->toBe([null, null, 'site_tagline', 'Site Tagline', 'site_tagline', 'Rate anything'])
        ->and($tagline->translation($target))->toBe("site_tagline in {$target}")
        ->and($tagline->fieldLabel())->toBeNull()
        ->and($tagline->qualifiedKey())->toBe('project_settings.site_tagline');
});

it('lists the content of every built-in static page, as the project stores it', function () {
    [$target] = twoTranslatedLocales();
    ProjectSettings::factory()->create(['static_pages' => staticPagesTranslatedInto([$target])]);

    $units = catalogUnitsOf(ProjectContentSection::StaticPages);
    $expected = collect(array_keys(config('static-pages.defaults')))
        ->map(fn (string $page): string => "static_pages:{$page}:content")
        ->all();

    expect(array_keys($units))->toBe($expected)
        ->and(unitLimits($units['static_pages:about:content']))->toBe([20000, true])
        ->and($units['static_pages:about:content']->reference)->toBe(config('static-pages.defaults.about.en.content'))
        ->and($units['static_pages:about:content']->translation($target))->toBe("[{$target}] ".config('static-pages.defaults.about.en.content'))
        ->and([$units['static_pages:about:content']->key, $units['static_pages:about:content']->label, $units['static_pages:about:content']->fieldLabel()])
        ->toBe(['about', 'About', 'Content']);
});

it('lists no static page title, not even one a project stored before titles were application text', function () {
    [$target] = twoTranslatedLocales();
    $pages = config('static-pages.defaults');
    $pages['about']['en']['title'] = 'About us';
    $pages['about'][$target] = ['title' => 'A translated title the project stored'];
    ProjectSettings::factory()->create(['static_pages' => $pages]);

    $ids = array_keys(catalogUnits());

    expect(array_filter($ids, fn (string $id): bool => str_ends_with($id, ':title') && str_starts_with($id, 'static_pages:')))->toBe([])
        ->and(translationCatalog()->find('static_pages:about:title'))->toBeNull();
});

it('takes static page text from the project only, never from the repository', function () {
    [$target] = twoTranslatedLocales();
    shipRepositoryContentTranslatedInto([$target]);
    $pages = config('static-pages.defaults');
    unset($pages['about'][$target]);
    $pages['about']['en']['content'] = 'About us, rewritten';
    ProjectSettings::factory()->create(['static_pages' => $pages]);

    $unit = catalogUnits()['static_pages:about:content'];

    expect(config("static-pages.defaults.about.{$target}.content"))->not->toBeNull()
        ->and($unit->reference)->toBe('About us, rewritten')
        ->and($unit->translation($target))->toBeNull();
});

it('lists an active category by its record id, with its slug as the business key', function () {
    [$target] = twoTranslatedLocales();
    ProjectSettings::factory()->create();
    $category = Category::factory()->create(['slug' => 'small-pets', 'name' => 'Rabbits & rodents', 'name_translations' => [$target => 'Кролики'], 'is_active' => true]);

    $unit = catalogUnits()["categories:{$category->id}:name"];

    expect([$unit->section, $unit->recordId, $unit->parentId, $unit->key, $unit->label, $unit->field, $unit->reference])
        ->toBe([ProjectContentSection::Categories, $category->id, null, 'small-pets', 'Rabbits & rodents', 'name', 'Rabbits & rodents'])
        ->and(unitLimits($unit))->toBe([80, false])
        ->and($unit->translation($target))->toBe('Кролики')
        ->and($unit->qualifiedKey())->toBe('categories.small-pets.name');
});

it('lists every tag', function () {
    ProjectSettings::factory()->create();
    $tag = Tag::factory()->create(['slug' => 'zoomies', 'name' => 'zoomies', 'name_translations' => null]);

    $unit = catalogUnits()["tags:{$tag->id}:name"];

    expect([$unit->section, $unit->recordId, $unit->key, $unit->label, $unit->field])
        ->toBe([ProjectContentSection::Tags, $tag->id, 'zoomies', 'zoomies', 'name'])
        ->and(unitLimits($unit))->toBe([80, false])
        ->and($unit->translations)->toBe([]);
});

it('lists the name and description of a medal members can see, a medal in tiers keeping its {count}, never a draft', function () {
    ProjectSettings::factory()->create();
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    $voter->forceFill(['status' => EngagementMedal::ACTIVE, 'name_translations' => ['ru' => 'Голосующий']])->save();
    $draft = EngagementMedal::query()->where('key', 'game-on')->sole();

    $units = catalogUnits();
    $name = $units["engagement_medals:{$voter->id}:name"];

    expect([$name->section, $name->recordId, $name->key, $name->label, $name->field])
        ->toBe([ProjectContentSection::EngagementMedals, $voter->id, 'voter', 'The Voter', 'name'])
        ->and(unitLimits($name))->toBe([40, false])
        ->and($name->translations)->toBe(['ru' => 'Голосующий'])
        ->and(unitLimits($units["engagement_medals:{$voter->id}:description"]))->toBe([160, true])
        ->and($units["engagement_medals:{$voter->id}:description"]->usage)->toContain('{count} is the tier’s threshold')
        ->and($units)->not->toHaveKey("engagement_medals:{$draft->id}:name");
});

it('lists the site levels while members see them, Engagement on the site', function () {
    ProjectSettings::factory()->create();
    $level = EngagementLadderStep::query()->where('position', 4)->sole();

    expect(catalogUnits())->not->toHaveKey("engagement_levels:{$level->id}:name");

    allowEngagementOnSite();
    $unit = catalogUnits()["engagement_levels:{$level->id}:name"];

    expect([$unit->section, $unit->key, $unit->label, $unit->reference])->toBe([ProjectContentSection::EngagementLevels, 'level-4', 'Level 4', 'Connoisseur'])
        ->and(unitLimits($unit))->toBe([40, false]);
});

it('lists the medal collections while members see them', function () {
    ProjectSettings::factory()->create();
    $welcome = EngagementCollection::query()->where('key', 'welcome')->sole();

    expect(catalogUnits())->not->toHaveKey("engagement_collections:{$welcome->id}:name");

    allowEngagementOnSite();
    $unit = catalogUnits()["engagement_collections:{$welcome->id}:name"];

    expect([$unit->section, $unit->key, $unit->reference])->toBe([ProjectContentSection::EngagementCollections, 'welcome', 'Welcome'])
        ->and(unitLimits($unit))->toBe([40, false]);
});

it('saves a medal collection translation, reads it back, and takes it away with a blank, keeping its other languages', function () {
    ProjectSettings::factory()->create();
    allowEngagementOnSite();
    $welcome = EngagementCollection::query()->where('key', 'welcome')->sole();
    $id = "engagement_collections:{$welcome->id}:name";
    $catalog = app(ProjectTranslationCatalog::class);

    DB::transaction(fn () => $catalog->write($id, 'ru', 'Добро пожаловать', function (): void {}));
    DB::transaction(fn () => $catalog->write($id, 'de', 'Willkommen', function (): void {}));

    $listed = collect($catalog->unitsIn(ProjectContentSection::EngagementCollections))->firstWhere('id', $id);

    expect($welcome->fresh()->name_translations)->toBe(['ru' => 'Добро пожаловать', 'de' => 'Willkommen'])
        ->and($catalog->find($id)?->translation('ru'))->toBe('Добро пожаловать')
        ->and($listed?->translation('de'))->toBe('Willkommen');

    DB::transaction(fn () => $catalog->write($id, 'ru', '', function (): void {}));

    expect($welcome->fresh()->name_translations)->toBe(['de' => 'Willkommen'])
        ->and($catalog->find($id)?->translation('ru'))->toBeNull();
});

it('lists an archived medal only while members have it', function () {
    ProjectSettings::factory()->create();
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();
    $medal->forceFill(['status' => EngagementMedal::ARCHIVED])->save();

    expect(catalogUnits())->not->toHaveKey("engagement_medals:{$medal->id}:name");

    EngagementMedalAward::query()->create(['user_id' => User::factory()->create()->id, 'medal_id' => $medal->id, 'source' => 'rule', 'awarded_at' => now()]);

    expect(catalogUnits())->toHaveKey("engagement_medals:{$medal->id}:name");
});

it('saves a medal translation whatever its condition, without telling the engine anything changed', function () {
    ProjectSettings::factory()->create();
    $medal = EngagementMedal::query()->where('key', 'game-on')->sole();
    $medal->forceFill(['status' => EngagementMedal::ACTIVE])->save();
    // A condition the engine can no longer read, as a signal retired would leave one.
    EngagementMedal::query()->whereKey($medal->id)->update(['condition' => json_encode(['rows' => [['signal' => 'gone.away', 'count' => 'count']]])]);
    Cache::put(EngagementMedal::SIGNALS_KEY, ['game.completed']);

    DB::transaction(fn () => app(ProjectTranslationCatalog::class)->write("engagement_medals:{$medal->id}:name", 'ru', 'Играем!', function (): void {}));

    expect($medal->fresh()->name_translations)->toBe(['ru' => 'Играем!'])
        ->and(Cache::get(EngagementMedal::SIGNALS_KEY))->toBe(['game.completed']);
});

it('lists the label and description of an active rating group', function () {
    [$target] = twoTranslatedLocales();
    ProjectSettings::factory()->create();
    $group = RatingGroup::factory()->create(['key' => 'vibe', 'label' => 'Vibe', 'description' => 'What is this pet like?', 'label_translations' => [$target => 'Характер'], 'is_active' => true]);

    $units = catalogUnits();
    $label = $units["rating_groups:{$group->id}:label"];
    $description = $units["rating_groups:{$group->id}:description"];

    expect([$label->key, $label->label, $label->field, $label->reference, $label->translation($target)])->toBe(['vibe', 'Vibe', 'label', 'Vibe', 'Характер'])
        ->and(unitLimits($label))->toBe([120, false])
        ->and([$description->field, $description->reference, $description->translation($target)])->toBe(['description', 'What is this pet like?', null])
        ->and(unitLimits($description))->toBe([1000, true]);
});

it('lists the label and description of a live rating option, under its group', function () {
    ProjectSettings::factory()->create();
    $group = RatingGroup::factory()->create(['key' => 'vibe', 'label' => 'Vibe', 'is_active' => true]);
    $option = RatingOption::factory()->for($group, 'group')->create(['key' => 'chaos_gremlin', 'label' => 'Chaos gremlin', 'description' => 'Knocks things over', 'is_active' => true]);

    $units = catalogUnits();
    $label = $units["rating_options:{$option->id}:label"];

    expect([$label->recordId, $label->parentId, $label->key, $label->label, $label->field])
        ->toBe([$option->id, $group->id, 'vibe.chaos_gremlin', 'Vibe → Chaos gremlin', 'label'])
        ->and(unitLimits($label))->toBe([120, false])
        ->and(unitLimits($units["rating_options:{$option->id}:description"]))->toBe([1000, true])
        ->and($label->qualifiedKey())->toBe('rating_options.vibe.chaos_gremlin.label');
});

it('leaves out what no visitor sees', function () {
    ProjectSettings::factory()->create();
    $category = Category::factory()->create(['is_active' => false]);
    $group = RatingGroup::factory()->create(['is_active' => true]);
    $inactiveGroup = RatingGroup::factory()->create(['is_active' => false]);
    $inactive = RatingOption::factory()->for($group, 'group')->create(['is_active' => false]);
    $archived = RatingOption::factory()->for($group, 'group')->create(['is_active' => true, 'archived_at' => now()]);
    $orphan = RatingOption::factory()->for($inactiveGroup, 'group')->create(['is_active' => true]);

    $ids = array_keys(catalogUnits());

    expect($ids)->not->toContain("categories:{$category->id}:name")
        ->not->toContain("rating_groups:{$inactiveGroup->id}:label")
        ->not->toContain("rating_options:{$inactive->id}:label")
        ->not->toContain("rating_options:{$archived->id}:label")
        ->not->toContain("rating_options:{$orphan->id}:label")
        ->toContain("rating_groups:{$group->id}:label");
});

it('needs no translation where the English text is blank', function (mixed $blank) {
    ProjectSettings::factory()->create(['site_description' => $blank]);
    $group = RatingGroup::factory()->create(['description' => $blank, 'is_active' => true]);

    $units = catalogUnits();

    expect($units['project_settings:site_description']->requiresTranslation())->toBeFalse()
        ->and($units["rating_groups:{$group->id}:description"]->requiresTranslation())->toBeFalse()
        ->and($units["rating_groups:{$group->id}:label"]->requiresTranslation())->toBeTrue();
})->with(['null' => [null], 'empty' => [''], 'spaces' => ['   ']]);

it('reads a stored translation as one, and anything else as missing', function (mixed $value) {
    [$target, $other] = twoTranslatedLocales();
    ProjectSettings::factory()->create();
    $category = Category::factory()->create(['name_translations' => [$target => $value, $other => 'Text'], 'is_active' => true]);

    $unit = catalogUnits()["categories:{$category->id}:name"];

    expect($unit->translation($target))->toBeNull()
        ->and($unit->isTranslatedInto($target))->toBeFalse()
        ->and($unit->translation($other))->toBe('Text')
        ->and($unit->isTranslatedInto($other))->toBeTrue()
        // English is the base column, translated by definition.
        ->and($unit->isTranslatedInto('en'))->toBeTrue();
})->with('not a translation');

it('finds the placeholders of the English text, each once and in order', function () {
    ProjectSettings::factory()->create();
    $category = Category::factory()->create(['name' => 'Write to {contact_email} about {site_name} via {contact_email} {not one}', 'is_active' => true]);

    expect(catalogUnits()["categories:{$category->id}:name"]->placeholders())->toBe(['{contact_email}', '{site_name}']);
});

// Identity -----------------------------------------------------------------------

it('keeps a unit\'s id when its name, slug or key is changed', function () {
    ProjectSettings::factory()->create();
    $category = Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'is_active' => true]);
    $group = RatingGroup::factory()->create(['key' => 'size', 'label' => 'Size', 'is_active' => true]);
    $option = RatingOption::factory()->for($group, 'group')->create(['key' => 'large', 'label' => 'Large', 'is_active' => true]);

    $before = array_keys(catalogUnits());

    $category->update(['slug' => 'canines', 'name' => 'Canines']);
    $group->update(['key' => 'dimensions', 'label' => 'Dimensions']);
    $option->update(['key' => 'big', 'label' => 'Big']);

    $after = catalogUnits();

    expect(array_keys($after))->toBe($before)
        ->and($after["categories:{$category->id}:name"]->key)->toBe('canines')
        ->and($after["rating_options:{$option->id}:label"]->label)->toBe('Dimensions → Big');
});

it('finds one unit by its id, the same as the list has it, reading only its own row', function () {
    [$target] = twoTranslatedLocales();
    ProjectSettings::factory()->create();
    Category::factory()->count(3)->create(['is_active' => true]);
    $group = RatingGroup::factory()->create(['is_active' => true]);
    $option = RatingOption::factory()->for($group, 'group')->create(['label_translations' => [$target => 'X'], 'is_active' => true]);
    $units = catalogUnits();

    DB::enableQueryLog();
    $found = translationCatalog()->find("rating_options:{$option->id}:label");
    $queries = collect(DB::getQueryLog())->pluck('query');

    expect($found)->toEqual($units["rating_options:{$option->id}:label"])
        ->and($queries->filter(fn (string $query): bool => preg_match('/from\s+["`]?categories["`]?(\s|$)/i', $query) === 1))->toBeEmpty()
        ->and(translationCatalog()->find('project_settings:site_name'))->toEqual($units['project_settings:site_name'])
        ->and(translationCatalog()->find('static_pages:contact:content'))->toEqual($units['static_pages:contact:content']);
});

it('finds nothing for an id that names nothing the catalog lists', function (Closure $id) {
    ProjectSettings::factory()->create();
    Category::factory()->create(['is_active' => true]);

    expect(translationCatalog()->find($id()))->toBeNull();
})->with([
    'not a string' => [fn (): mixed => 42],
    'an array' => [fn (): mixed => ['categories', 1, 'name']],
    'empty' => [fn (): string => ''],
    'a section alone' => [fn (): string => 'categories'],
    'an unknown section' => [fn (): string => 'posts:1:title'],
    'a field the section does not translate' => [fn (): string => 'categories:'.Category::query()->value('id').':slug'],
    'a record id that is not a number' => [fn (): string => 'categories:abc:name'],
    'a record id written with a leading zero' => [fn (): string => 'categories:0'.Category::query()->value('id').':name'],
    'a record id of zero' => [fn (): string => 'categories:0:name'],
    'a deleted record' => [fn (): string => 'categories:'.(Category::query()->max('id') + 1).':name'],
    'an inactive record' => [fn (): string => 'categories:'.Category::factory()->create(['is_active' => false])->id.':name'],
    'one part too many' => [fn (): string => 'categories:'.Category::query()->value('id').':name:extra'],
    'a static page that is not built in' => [fn (): string => 'static_pages:imprint:content'],
    'a static page title, which is application text' => [fn (): string => 'static_pages:about:title'],
    'a setting that is not translated' => [fn (): string => 'project_settings:enabled_locales'],
    'a setting with a record id' => [fn (): string => 'project_settings:1:site_name'],
]);

// Limits -------------------------------------------------------------------------

it('holds every translation to the limits of the English field it translates', function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
    $fields = ProjectTranslationCatalog::FIELDS;
    // The project settings and static pages: one character over each limit is refused, the limit itself saved.
    $settings = Livewire::test(ProjectSettingsPage::class);

    foreach ($fields['project_settings'] as $field => [$limit]) {
        $settings->set("data.{$field}", str_repeat('s', $limit + 1))->call('save')->assertHasErrors(["data.{$field}" => 'max'])
            ->set("data.{$field}", str_repeat('s', $limit))->call('save')->assertHasNoErrors();
    }

    foreach ($fields['static_pages'] as $field => [$limit]) {
        $settings->set("data.static_pages.about.en.{$field}", str_repeat('p', $limit + 1))->call('save')->assertHasErrors(["data.static_pages.about.en.{$field}" => 'max'])
            ->set("data.static_pages.about.en.{$field}", str_repeat('p', $limit))->call('save')->assertHasNoErrors();
    }

    expect($fields['project_settings']['site_description'][1])->toBeTrue()
        ->and($fields['static_pages']['content'][1])->toBeTrue();

    // Categories and tags are named in a drawer: a name one character over the limit is refused, one at it saved.
    foreach (['categories' => ManageCategories::class, 'tags' => ManageTags::class] as $section => $drawer) {
        [$limit, $multiline] = $fields[$section]['name'];

        expect($multiline)->toBeFalse();

        Livewire::test($drawer)->call('create')
            ->set('draftName', str_repeat('n', $limit + 1))->set('draftSlug', "{$section}-limit")->call('save')->assertHasErrors(['draftName' => 'max'])
            ->set('draftName', str_repeat('n', $limit))->call('save')->assertHasNoErrors();
    }

    // A rating group's settings and its options' drawer: one character over each limit is refused, the limit itself saved.
    $group = RatingGroup::factory()->create(['is_active' => false]);
    $editor = Livewire::test(EditRatingGroup::class, ['record' => $group->id]);

    foreach (['label' => 'draftLabel', 'description' => 'draftDescription'] as $field => $property) {
        [$limit] = $fields['rating_groups'][$field];

        $editor->set($property, str_repeat('g', $limit + 1))->dispatch('save-rating-group')->assertHasErrors([$property => 'max'])
            ->set($property, str_repeat('g', $limit))->dispatch('save-rating-group')->assertHasNoErrors();
    }

    foreach (['label' => 'draftOptionLabel', 'description' => 'draftOptionDescription'] as $field => $property) {
        [$limit] = $fields['rating_options'][$field];

        $editor->call('createOption')->set('draftOptionLabel', 'Option')->set('draftOptionKey', "limit_{$field}")
            ->set($property, str_repeat('o', $limit + 1))->call('saveOption')->assertHasErrors([$property => 'max'])
            ->set($property, str_repeat('o', $limit))->call('saveOption')->assertHasNoErrors();
    }

    expect($fields['rating_groups']['description'][1])->toBeTrue()
        ->and($fields['rating_options']['description'][1])->toBeTrue()
        ->and($fields['rating_groups']['label'][1])->toBeFalse()
        ->and($fields['rating_options']['label'][1])->toBeFalse();

    // A push's English, on Growth → Notifications' Messages: one character over each limit is refused, the limit itself saved.
    $messages = Livewire::test(PushNotificationsPage::class);

    foreach (['title', 'body'] as $field) {
        [$limit] = $fields['push_messages'][$field];

        $messages->set("drafts.new_duel.{$field}", str_repeat('m', $limit + 1))->call('saveMessage', 'new_duel')->assertHasErrors(["drafts.new_duel.{$field}" => 'max'])
            ->set("drafts.new_duel.{$field}", str_repeat('m', $limit))->call('saveMessage', 'new_duel')->assertHasNoErrors();
    }

    expect($fields['push_messages']['body'][1])->toBeTrue()
        ->and($fields['push_messages']['title'][1])->toBeFalse();

    // A medal's English, on its own page: one character over each limit is refused, the limit itself saved.
    $medal = Livewire::test(EngagementMedalPage::class, ['medal' => 'game-on']);

    foreach ($fields['engagement_medals'] as $field => [$limit]) {
        $medal->set("data.{$field}", str_repeat('m', $limit + 1))->dispatch('save-engagement-medal')->assertHasErrors(["data.{$field}" => 'max'])
            ->set("data.{$field}", str_repeat('m', $limit))->dispatch('save-engagement-medal')->assertHasNoErrors();
    }

    expect($fields['engagement_medals']['description'][1])->toBeTrue()
        ->and($fields['engagement_medals']['name'][1])->toBeFalse();
});

it('translates the same settings and page fields the repository ships', function () {
    expect(array_keys(ProjectTranslationCatalog::FIELDS['project_settings']))->toBe(PresetSettingsBuilder::TRANSLATABLE)
        ->and(array_keys(ProjectTranslationCatalog::FIELDS['static_pages']))->toBe(RepositoryTranslations::STATIC_PAGE_FIELDS)
        ->and(array_keys(ProjectTranslationCatalog::FIELDS))->toBe(array_map(fn (ProjectContentSection $section): string => $section->value, ProjectContentSection::cases()));
});

// Reading ------------------------------------------------------------------------

it('runs on the bootstrap until the project has a settings row', function () {
    expect(ProjectSettings::query()->exists())->toBeFalse();

    $units = catalogUnits();

    expect($units['project_settings:site_name']->reference)->toBe('RateGuru')
        ->and($units['static_pages:about:content']->reference)->toBe(config('static-pages.defaults.about.en.content'));
});

it('reads all content with one query per section, however much of it there is', function () {
    ProjectSettings::factory()->create();
    $seed = function (int $count): void {
        Category::factory()->count($count)->create(['is_active' => true]);
        Tag::factory()->count($count)->create();
        RatingGroup::factory()->count($count)->create(['is_active' => true])
            ->each(fn (RatingGroup $group) => RatingOption::factory()->count(2)->for($group, 'group')->create(['is_active' => true]));

        foreach (range(1, min($count, 3)) as $game) {
            publishableGameDraft(rounds: 2);
        }
    };
    $queries = function (): int {
        // As a request reads them: the project's settings once, for whether members see the site's levels.
        app(ProjectSettingsManager::class)->flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        translationCatalog()->units();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $seed(1);
    $few = $queries();
    $seed(12);
    $many = $queries();

    // The settings row, categories, rating groups, options and their groups, tags;
    // games, then rounds, options, results and flow steps with what they belong to; the pushes' texts; the medals;
    // the project's settings, for whether members see the site's levels, the medals' collections, the quests, the challenges, the leaderboards and the titles, and those.
    expect($few)->toBe($many)
        ->and($many)->toBeLessThanOrEqual(29)
        ->and(count(catalogUnits()))->toBeGreaterThan(13 * 5);
});
