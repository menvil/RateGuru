<?php

use App\Actions\Translations\UpdateProjectTranslationAction;
use App\Enums\UserRole;
use App\Filament\Pages\TranslationCenterPage;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Models\Category;
use App\Models\EngagementMedal;
use App\Models\GameRound;
use App\Models\GameRoundOption;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\Tag;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\TranslationEngine\Data\TranslationItem;
use App\Support\TranslationEngine\Data\TranslationProviderResponse;
use App\Support\TranslationEngine\Enums\TranslationErrorCode;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationCompleteness;
use App\Support\Translations\ProjectTranslationRequestFactory;
use App\Support\Translations\ProjectTranslationUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Attributes\Url;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Translation Center: one target language, every unit of the project's
 * content in one list, saved one unit at a time where the content already
 * keeps its translations. The server sends every unit once, as data, and the
 * browser draws the rows from it (the Browser tests watch that); these tests
 * read the data and the row the page renders for the browser to draw from,
 * and drive it the way the browser does — and the way no browser would.
 */
function translationCenter(mixed $locale = null, array $query = []): Testable
{
    return Livewire::withQueryParams(array_filter(['locale' => $locale, ...$query], fn (mixed $value): bool => $value !== null))
        ->test(TranslationCenterPage::class);
}

/** @return list<array<string, mixed>> every unit, as the browser reads them from the page */
function translationUnitsSent(Testable $page): array
{
    $script = livewireDom($page)->query('//script[@type="application/json"][@data-translation-units]')->item(0);

    return $script instanceof DOMElement ? json_decode((string) $script->textContent, true, flags: JSON_THROW_ON_ERROR) : [];
}

/** One unit as the page sends it for its row, or null when the page does not list it. */
function translationUnitSent(Testable $page, string $unit): ?array
{
    return collect(translationUnitsSent($page))->firstWhere('id', $unit);
}

/** @return list<string> the units the page lists, in its order */
function translationRows(Testable $page): array
{
    return array_column(translationUnitsSent($page), 'id');
}

/** The row every unit is drawn from in the browser, as the page renders it once. */
function translationRowTemplate(Testable $page): string
{
    return (string) livewireFragment($page, "//*[@role='table']/template[@x-for='(unit, index) in drawn']");
}

/** @return array<string, string> the header's figures, label => value */
function translationCenterStats(Testable $page): array
{
    $xpath = livewireDom($page);
    $stats = [];

    foreach ($xpath->query("//dl[contains(@class, 'rg-admin-stats')]/div") as $stat) {
        $stats[trim($xpath->query('dt', $stat)->item(0)->textContent)] = trim((string) preg_replace('/\s+/', ' ', $xpath->query('dd', $stat)->item(0)->textContent));
    }

    return $stats;
}

/** @return list<string> the target languages the combobox offers, in its order */
function translationTargets(Testable $page): array
{
    return array_map(
        fn (DOMElement $option): string => $option->getAttribute('data-value'),
        iterator_to_array(livewireDom($page)->query("//*[@id='rg-admin-translation-target-listbox']//*[@role='option']")),
    );
}

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
});

afterEach(fn () => removeCatalogScratchDirectory($this));

// Access and the screen -------------------------------------------------------------

it('is for administrators and translators, never moderators or members', function () {
    $this->get(TranslationCenterPage::getUrl())->assertOk();
    $this->actingAs(User::factory()->translator()->create())->get(TranslationCenterPage::getUrl())->assertOk();

    foreach ([User::factory()->moderator()->create(), User::factory()->create()] as $user) {
        $this->actingAs($user)->get(TranslationCenterPage::getUrl())->assertForbidden();
    }
});

it('stops answering an administrator who loses the role, saves included', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    $page = translationCenter($target);

    auth()->user()->update(['role' => UserRole::Moderator]);

    $page->call('save', "categories:{$category->id}:name", $target, 'Text')->assertForbidden();

    expect($category->fresh()->name_translations)->toBeNull();
});

it('draws the screen in Admin v2, without Filament\'s table, sections, modals or legacy heading', function () {
    $html = $this->get(TranslationCenterPage::getUrl())->assertOk()->getContent();

    expect($html)
        ->toContain('rg-admin-translation-center__header')
        ->toContain('role="table"')
        ->toContain('rg-admin-main')
        ->toContain('The site’s own texts — menus, buttons, emails — come with a release and are under Site texts.')
        ->not->toContain('fi-ta-')
        ->not->toContain('fi-section')
        ->not->toContain('fi-header-heading')
        ->not->toContain('fi-page-header-main-ctn')
        ->and(substr_count($html, '<h1'))->toBe(1);

    $source = (string) file_get_contents(app_path('Filament/Pages/TranslationCenterPage.php'));

    expect($source)->not->toContain('Filament\Notifications')->not->toContain('HasTable')->not->toContain('Filament\Actions');
});

it('sends nothing to the server while typing or filtering: no field is bound to Livewire', function () {
    $views = collect(File::allFiles(resource_path('views/filament/pages/translation-center')))
        ->map(fn (SplFileInfo $file): string => $file->getContents())
        ->push((string) file_get_contents(resource_path('views/filament/pages/translation-center.blade.php')))
        ->implode("\n");

    expect($views)->not->toContain('wire:model')
        ->and(translationCenter()->html())->not->toContain('wire:model');
});

it('offers AI translate on a missing row and an alternative on a saved one', function () {
    [$target] = twoTranslatedLocales();
    $missing = untranslatedCategory();
    $saved = Category::factory()->create(['name' => 'Dogs', 'name_translations' => [$target => 'Собаки'], 'is_active' => true]);
    $page = translationCenter($target);

    $aiButton = (string) livewireFragment($page, "//*[@role='table']/template//button[.//*[@x-text='aiLabel(unit)']]");

    // Shown as each row is drawn, labelled by its state (aiLabel): AI translate for nothing stored, Suggest alternative for a translation.
    expect($aiButton)->toContain('x-show="offersAi(unit)"')->not->toContain('x-cloak')
        ->and(translationUnitSent($page, "categories:{$missing->id}:name")['stored'])->toBe('')
        ->and(translationUnitSent($page, "categories:{$saved->id}:name")['stored'])->toBe('Собаки');
});

it('sends every unit once, as data the browser draws the rows from, and draws no row itself', function () {
    [$target] = twoTranslatedLocales();
    untranslatedCategory();
    $html = $this->get(TranslationCenterPage::getUrl(['locale' => $target]))->assertOk()->getContent();

    expect(array_column(translationUnitsSent(translationCenter($target)), 'id'))->toBe(array_column(translationCenter($target)->viewData('rows'), 'id'))
        // The row is a template, drawn by the browser for the rows the filters show; none is drawn here.
        ->and(livewireDom($html)->query("//*[@role='table']//*[@role='row'][@data-unit]")->length)->toBe(0)
        ->and(livewireDom($html)->query("//*[@role='table']/template[@x-for='(unit, index) in drawn']")->length)->toBe(1)
        // Fifty at a time, the next ones as the list nears the screen or Show more is pressed.
        ->and(translationCenter($target)->viewData('client')['drawnAtOnce'])->toBe(TranslationCenterPage::DRAWN_AT_ONCE)
        ->and(TranslationCenterPage::DRAWN_AT_ONCE)->toBe(50)
        ->and(livewireFragment($html, "//*[@x-ref='more']"))->toContain('x-show="drawn.length &lt; shown"')->toContain('x-on:click="drawMore(true)"')
        // The table counts every row it shows, drawn or not.
        ->and(livewireFragment($html, "//*[@role='table']"))->toContain('x-bind:aria-rowcount="shown + 1"');
});

it('sends a unit\'s text as text, never as markup inside the page', function () {
    [$target] = twoTranslatedLocales();
    $category = Category::factory()->create(['name' => '</script><img src=x onerror=alert(1)>', 'name_translations' => [$target => '<b>Жирный</b>'], 'is_active' => true]);
    $page = translationCenter($target);

    expect($page->html())->not->toContain('<img src=x')->not->toContain('<b>Жирный</b>')
        ->and($page->html())->toContain(trim(json_encode('</script><img src=x onerror=alert(1)>', JSON_HEX_TAG | JSON_UNESCAPED_SLASHES), '"'))
        ->and(translationUnitSent($page, "categories:{$category->id}:name"))->toMatchArray(['reference' => '</script><img src=x onerror=alert(1)>', 'stored' => '<b>Жирный</b>'])
        // Drawn as text: the English, the name and the field are each written with x-text.
        ->and(translationRowTemplate($page))->toContain('x-text="units[unit].reference"')->not->toContain('x-html="units[unit].reference"');
});

// The target language ---------------------------------------------------------------

it('opens on the first enabled language besides English', function () {
    [$first, $second] = twoTranslatedLocales();
    offerLocales([$second]);

    expect(translationCenter()->get('locale'))->toBe($second);
});

it('opens on the first installed language when no language besides English is enabled', function () {
    offerLocales([]);

    expect(translationCenter()->get('locale'))->toBe(translatedLocales()[0]);
});

it('opens on the language the URL names, disabled or not', function () {
    [, $withheld] = twoTranslatedLocales();
    offerEveryInstalledLocaleExcept($withheld);

    $page = translationCenter($withheld);

    expect($page->get('locale'))->toBe($withheld)
        ->and(livewireFragment($page, "//*[@id='rg-admin-translation-target-trigger']"))
        ->toContain(e(config("locales.supported.{$withheld}.label")))
        ->toContain('Disabled');
});

it('falls back to the default target for a language it cannot translate into', function (mixed $locale) {
    [$first] = twoTranslatedLocales();
    offerEveryInstalledLocale();

    $page = translationCenter($locale);

    expect($page->get('locale'))->toBe($first);

    $page->set('locale', $locale);

    expect($page->get('locale'))->toBe($first);
})->with([
    'English, the reference' => ['en'],
    'not installed' => ['xx'],
    'empty' => [''],
    'a list' => [['de']],
]);

it('switches the target language on the server, keeping it in the URL', function () {
    [$first, $second] = twoTranslatedLocales();
    $page = translationCenter($first)->set('locale', $second);

    expect($page->get('locale'))->toBe($second)
        ->and(livewireFragment($page, "//*[@role='row'][contains(@class, 'rg-admin-translation-row--head')]"))
        ->toMatch('/>'.preg_quote(e(config("locales.supported.{$second}.native")), '/').'<\/bdi>\s*· '.$second.'/u');

    $attribute = collect((new ReflectionProperty(TranslationCenterPage::class, 'locale'))->getAttributes())->first()?->newInstance();

    expect($attribute)->toBeInstanceOf(Url::class)
        ->and($attribute->keep)->toBeTrue()
        ->and($attribute->history)->toBeFalse();
});

it('offers every installed language but English, enabled or not, in config order', function () {
    [, $withheld] = twoTranslatedLocales();
    offerEveryInstalledLocaleExcept($withheld);

    $page = translationCenter();
    $listbox = (string) livewireFragment($page, "//*[@id='rg-admin-translation-target-listbox']");

    expect(translationTargets($page))->toBe(translatedLocales())
        ->and($listbox)->toContain($withheld.' · disabled ·')
        ->not->toContain('English');
});

it('draws an empty screen when no language besides English is installed', function () {
    config(['locales.supported' => ['en' => config('locales.supported.en')]]);

    $page = translationCenter('de');

    expect($page->get('locale'))->toBeNull()
        ->and($page->html())->toContain('No language to translate into')->not->toContain('role="table"');
});

it('holds sixty languages in its one combobox', function () {
    $codes = installLanguagesUpTo(60);

    $page = translationCenter();

    expect(translationTargets($page))->toBe(array_values(array_diff($codes, ['en'])))
        ->and(livewireFragment($page, "//*[@id='rg-admin-translation-target-search']"))->toContain('placeholder="Search 59 target languages"');
});

// Header -----------------------------------------------------------------------------

it('counts the target language\'s items exactly as Languages does', function () {
    [$target] = twoTranslatedLocales();
    untranslatedCategory();
    Tag::factory()->create(['name_translations' => [$target => 'Tag']]);
    $report = app(ProjectTranslationCompleteness::class)->report($target);

    expect(translationCenterStats(translationCenter($target)))->toBe([
        'Total items' => (string) $report->required,
        'Translated' => (string) $report->translated,
        'Missing' => (string) count($report->missing),
        'Completion' => $report->percentage().'%',
    ]);
});

// Rows -------------------------------------------------------------------------------

it('lists every unit that needs a translation, in the catalog\'s order, and none that needs none', function () {
    [$target] = twoTranslatedLocales();
    untranslatedCategory();
    $group = RatingGroup::factory()->create(['description' => null, 'is_active' => true]);
    RatingOption::factory()->for($group, 'group')->create(['is_active' => true]);
    Category::factory()->create(['is_active' => false]);

    $expected = collect(app(ProjectTranslationCatalog::class)->units())
        ->filter(fn (ProjectTranslationUnit $unit): bool => $unit->requiresTranslation())
        ->pluck('id')
        ->values()
        ->all();

    expect(translationRows(translationCenter($target)))->toBe($expected)
        ->not->toContain("rating_groups:{$group->id}:description");
});

it('sends each row what the reference draws of it: item, English and the target field with its state', function () {
    [$target] = twoTranslatedLocales();
    $category = Category::factory()->create(['slug' => 'small-pets', 'name' => 'Rabbits & rodents', 'is_active' => true]);
    $page = translationCenter($target);

    expect(translationUnitSent($page, "categories:{$category->id}:name"))->toBe([
        'id' => "categories:{$category->id}:name",
        'dom' => 'rg-admin-tr-13',
        'name' => 'Rabbits & rodents · Name',
        'section' => 'categories',
        'game' => '',
        'entity' => 'Rabbits & rodents',
        'field' => 'Name',
        'key' => 'categories.small-pets.name',
        'reference' => 'Rabbits & rodents',
        'max' => 80,
        'multiline' => false,
        'placeholders' => [],
        'stored' => '',
        'outdated' => false,
        'fingerprint' => translationCenterFingerprint($page, "categories:{$category->id}:name"),
        'sourceUrl' => ManageCategories::getUrl(['edit' => $category->id]),
        'change' => null,
        'previous' => null,
    ])
        ->and($page->viewData('client')['sectionLabels']['categories'])->toBe('Categories')
        ->and($page->viewData('client')['label'])->toBe(config("locales.supported.{$target}.label"));

    // Every row drawn from the one template, the unit's text written as text; its state, note, count and character
    // count are the browser's (state(), note(), length(), characters()).
    expect(translationRowTemplate($page))
        ->toContain('<span class="rg-admin-badge rg-admin-badge--outline" x-text="sectionLabel(unit)">')
        ->toContain('<div class="rg-admin-translation-row__entity" x-text="units[unit].entity"></div>')
        ->toContain('<template x-if="units[unit].field !== null"><div class="rg-admin-translation-row__field" x-text="units[unit].field"></div></template>')
        ->toContain('<div class="rg-admin-translation-row__key" x-text="units[unit].key"></div>')
        ->toContain('<li class="rg-admin-constraint-chip" x-text="\'Max \' + figure(units[unit].max)">')
        ->toContain('<li class="rg-admin-constraint-chip" x-text="units[unit].multiline ? \'Multiline\' : \'Single line\'">')
        ->toContain('lang="en" x-bind:class="{ \'rg-admin-translation-row__source--long\': units[unit].multiline }"')
        ->toContain('x-text="units[unit].reference"')
        ->toContain('<span x-text="characters(unit)"></span>')
        ->toContain('<a x-bind:href="units[unit].sourceUrl" class="rg-admin-link rg-admin-link--quiet rg-admin-translation-row__source-link">Edit source')
        ->toContain('<label class="rg-admin-sr-only" x-bind:for="units[unit].dom + \'-field\'" x-text="label + \' translation of \' + units[unit].name"></label>')
        ->toContain('type="text"')
        ->toContain('placeholder="Missing · type a translation or use AI translate"')
        ->toContain("x-bind:aria-describedby=\"error(unit) !== null ? units[unit].dom + '-note ' + units[unit].dom + '-counter ' + units[unit].dom + '-bulk' + ' ' + units[unit].dom + '-error' : units[unit].dom + '-note ' + units[unit].dom + '-counter ' + units[unit].dom + '-bulk'\"")
        ->toContain('x-bind:id="units[unit].dom + \'-note\'" x-show="! waiting(unit)" x-text="note(unit)"')
        ->toContain('<span x-text="length(unit) + \' / \' + figure(units[unit].max)"></span>')
        ->toContain('Save &amp; next');
});

it('writes a right-to-left language\'s field right to left, and every other left to right, in a line and a textarea alike', function () {
    $rtl = rightToLeftLocales()[0];
    $ltr = leftToRightTranslatedLocales()[0];
    $category = Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'is_active' => true]);
    $group = RatingGroup::factory()->create(['description' => 'What is it like?', 'is_active' => true]);
    $native = preg_quote(e(config("locales.supported.{$rtl}.native")), '/');

    $page = translationCenter($rtl);
    $row = translationRowTemplate($page);

    // A single line in an input, a multiline text in a textarea, both written the language's way.
    expect(translationUnitSent($page, "categories:{$category->id}:name")['multiline'])->toBeFalse()
        ->and(translationUnitSent($page, "rating_groups:{$group->id}:description")['multiline'])->toBeTrue()
        ->and($row)->toMatch('/<template x-if="! units\[unit\].multiline">.*<input[^>]*lang="'.$rtl.'"\s+dir="rtl"/s')
        ->and($row)->toMatch('/<template x-if="units\[unit\].multiline"><textarea[^>]*lang="'.$rtl.'"\s+dir="rtl"/')
        // The English beside it, and the screen around it, stay left to right; the language's name is read its own way.
        ->and($row)->toMatch('/<div class="rg-admin-translation-row__source" lang="en" x-bind:class=/')
        ->and($row)->toMatch("/<bdi lang=\"{$rtl}\" dir=\"rtl\"\\s*>{$native}<\\/bdi>\\s*· {$rtl}/u")
        ->and((string) livewireFragment($page, "//*[@role='columnheader'][3]"))->toMatch("/<bdi lang=\"{$rtl}\" dir=\"rtl\"\\s*>{$native}<\\/bdi>\\s*· {$rtl}/u");

    expect(translationRowTemplate(translationCenter($ltr)))->toMatch('/<input[^>]*lang="'.$ltr.'"\s+dir="ltr"/')->toMatch('/<textarea[^>]*lang="'.$ltr.'"\s+dir="ltr"/');
});

it('opens a row on its stored translation, and a multiline unit in a textarea', function () {
    [$target] = twoTranslatedLocales();
    $group = RatingGroup::factory()->create(['description' => 'What is it like?', 'description_translations' => [$target => 'Какой он?'], 'is_active' => true]);

    $page = translationCenter($target);

    // The field starts on the stored text (the browser's value, from stored), in a textarea as tall as it needs.
    expect(translationUnitSent($page, "rating_groups:{$group->id}:description"))->toMatchArray(['max' => 1000, 'multiline' => true, 'stored' => 'Какой он?'])
        ->and(translationRowTemplate($page))->toMatch('/<template x-if="units\[unit\].multiline"><textarea[^>]*x-bind:rows="units\[unit\].rows" x-model="units\[unit\].value"/');
});

it('offers the content of each static page and never its title, which is application text', function () {
    [$target] = twoTranslatedLocales();
    // A title a project stored before titles were application text, in English and translated.
    $pages = ProjectSettings::findOrFail(1)->static_pages;
    $pages['about']['en']['title'] = 'A title stored before';
    $pages['about'][$target] = ['title' => 'A translated title stored before'];
    ProjectSettings::query()->update(['static_pages' => json_encode($pages)]);

    $page = translationCenter($target, ['section' => 'static_pages']);

    $pageRows = array_values(array_filter(translationRows($page), fn (string $unit): bool => str_starts_with($unit, 'static_pages:')));

    expect($pageRows)->toBe(array_map(fn (string $key): string => "static_pages:{$key}:content", array_keys(config('static-pages.defaults'))))
        ->and(translationUnitSent($page, 'static_pages:about:title'))->toBeNull();

    $page->assertDontSee('A title stored before')->assertDontSee('A translated title stored before');
});

it('shows each placeholder the translation has to keep', function () {
    [$target] = twoTranslatedLocales();
    $pages = ProjectSettings::findOrFail(1)->static_pages;
    $pages['contact']['en']['content'] = 'Write to {contact_email}.';
    ProjectSettings::query()->update(['static_pages' => json_encode($pages)]);

    $page = translationCenter($target);

    expect(translationUnitSent($page, 'static_pages:contact:content')['placeholders'])->toBe(['{contact_email}'])
        ->and(translationRowTemplate($page))
        ->toContain('<template x-for="(token, place) in units[unit].placeholders" x-bind:key="place"><li class="rg-admin-constraint-chip rg-admin-constraint-chip--placeholder" x-text="token">')
        // The field's own hint stays the instruction, not the last placeholder listed.
        ->toContain('placeholder="Missing · type a translation or use AI translate"')
        ->not->toContain('placeholder="{contact_email}"');
});

it('links each unit to the editor of its English text', function () {
    [$target] = twoTranslatedLocales();
    $group = RatingGroup::factory()->create(['is_active' => true]);
    $option = RatingOption::factory()->for($group, 'group')->create(['is_active' => true]);
    $tag = Tag::factory()->create();
    $page = translationCenter($target);
    $source = fn (string $unit): ?string => translationUnitSent($page, $unit)['sourceUrl'];

    expect($source('project_settings:site_name'))->toStartWith(route('filament.admin.pages.project-settings'))
        ->and($source('static_pages:about:content'))->toStartWith(route('filament.admin.pages.project-settings'))
        ->and($source("tags:{$tag->id}:name"))->toBe(ManageTags::getUrl(['edit' => $tag->id]))
        ->and($source("rating_groups:{$group->id}:label"))->toStartWith(route('filament.admin.resources.rating-groups.edit', ['record' => $group]))
        // An option is edited on its group's page.
        ->and($source("rating_options:{$option->id}:label"))->toStartWith(route('filament.admin.resources.rating-groups.edit', ['record' => $group]));
});

it('hands the browser each unit with its stored text and limits, and nothing of other languages', function () {
    [$target, $other] = twoTranslatedLocales();
    $category = Category::factory()->create(['name' => 'Dogs', 'name_translations' => [$target => 'Собаки', $other => 'Кучета'], 'is_active' => true]);

    $page = translationCenter($target);
    $unit = translationUnitSent($page, "categories:{$category->id}:name");

    // What the browser searches is put together from what the row shows: the English, the name, the field, the key and the id.
    expect($page->viewData('client')['locale'])->toBe($target)
        ->and($unit)->toMatchArray(['section' => 'categories', 'max' => 80, 'multiline' => false, 'placeholders' => [], 'stored' => 'Собаки', 'reference' => 'Dogs', 'entity' => 'Dogs'])
        ->and($unit['key'])->toBe("categories.{$category->slug}.name")
        ->and($page->html())->not->toContain('Кучета');
});

it('draws the filters the URL carries, and no row before the browser has applied them', function () {
    [$target] = twoTranslatedLocales();
    $page = translationCenter($target, ['q' => '  dogs  ', 'section' => 'categories', 'mode' => 'missing']);

    expect(livewireFragment($page, "//*[@id='rg-admin-translation-search']"))->toContain('value="dogs"')
        ->and(livewireFragment($page, "//*[@id='rg-admin-translation-section']"))->toContain('Section:<span x-text="triggers[selected]">Categories</span>')
        ->and(livewireFragment($page, "//*[@role='radiogroup']"))->toContain('aria-checked="true" tabindex="0" x-bind:aria-checked="selected === \'missing\'')
        // The rows are the browser's, drawn once it has read the filters: none flashes unfiltered first.
        ->and(livewireDom($page)->query("//*[@role='table']//*[@role='row'][@data-unit]")->length)->toBe(0);

    $plain = translationCenter($target, ['section' => 'posts', 'mode' => 'everything']);

    expect(livewireFragment($plain, "//*[@id='rg-admin-translation-section']"))->toContain('Section:<span x-text="triggers[selected]">All</span>');
});

// Outdated translations ---------------------------------------------------------------

it('marks a translation made from older English, keeping it on the row beside the English it was made from', function () {
    [$target] = twoTranslatedLocales();
    $category = outdatedCategory($target, 'Willkommen', 'Welcome', 'Hello');
    $unit = "categories:{$category->id}:name";
    $page = translationCenter($target);

    $sent = translationUnitSent($page, $unit);

    expect(collect($page->viewData('rows'))->firstWhere('id', $unit))->toMatchArray(['stored' => 'Willkommen', 'outdated' => true, 'translatedFrom' => 'Welcome'])
        // Still stored, and still what visitors see, until the row is saved.
        ->and($sent)->toMatchArray(['reference' => 'Hello', 'stored' => 'Willkommen', 'outdated' => true])
        // What changed: the word taken out and the word put in, in their sentence, drawn as Site texts draws it.
        ->and($sent['change'])->toContain('<del><span class="rg-admin-sr-only">Removed: </span>Welcome</del><ins><span class="rg-admin-sr-only">Added: </span>Hello</ins>')
        // A short text needs no note and no old English in full.
        ->and($sent['change'])->not->toContain('A long text')
        ->and($sent['previous'])->toBeNull()
        // The badge, the note and Update with AI are the browser's, from the row's state (state(), note(), aiLabel()).
        ->and(translationRowTemplate($page))
        ->toContain('<template x-if="units[unit].change !== null"><div class="rg-admin-translation-row__previous" x-show="units[unit].outdated"><span class="rg-admin-translation-row__previous-label">Changed since it was translated</span><div class="rg-admin-translation-row__previous-change" x-html="units[unit].change"></div>')
        ->toContain('English changed · update</span>')
        ->toContain("'rg-admin-translation-row--outdated': state(unit) === 'outdated'");
});

it('marks neither a current translation nor one with nothing recorded of its English', function () {
    [$target] = twoTranslatedLocales();
    $current = untranslatedCategory('Cats');
    $page = translationCenter($target);
    $page->call('save', "categories:{$current->id}:name", $target, 'Katzen', translationCenterFingerprint($page, "categories:{$current->id}:name"));
    $unknown = Category::factory()->create(['name' => 'Dogs', 'name_translations' => [$target => 'Hunde'], 'is_active' => true]);
    $unknown->update(['name' => 'Puppies']);
    $page = translationCenter($target);

    foreach (["categories:{$current->id}:name", "categories:{$unknown->id}:name"] as $unit) {
        expect(collect($page->viewData('rows'))->firstWhere('id', $unit))->toMatchArray(['outdated' => false, 'translatedFrom' => null])
            ->and(translationUnitSent($page, $unit))->toMatchArray(['outdated' => false, 'change' => null, 'previous' => null])
            ->and(translationUnitSent($page, $unit)['stored'])->not->toBe('');
    }
});

it('shows what changed in a long text sentence by sentence, says to read it all again, and keeps the old English in full', function () {
    [$target] = twoTranslatedLocales();
    $before = "Welcome to our community. Post your pets. Vote for the cutest ones.\nBe kind to each other.";
    $pages = staticPagesTranslatedInto([$target]);
    $pages['about']['en']['content'] = $before;
    ProjectSettings::query()->update(['static_pages' => json_encode($pages)]);
    app(UpdateProjectTranslationAction::class)->handle(User::factory()->admin()->create(), 'static_pages:about:content', $target, "[{$target}] translated");
    $pages['about']['en']['content'] = "Welcome to our community. Post your cats and dogs. Vote for the cutest ones.\nBe kind to each other.";
    ProjectSettings::query()->update(['static_pages' => json_encode($pages)]);

    $page = translationCenter($target);
    $sent = translationUnitSent($page, 'static_pages:about:content');

    expect($sent['change'])
        // Only the changed sentence, whole, with what was taken out and put in.
        ->toContain('<p class="rg-admin-translation-row__change">Post your')
        ->toContain('<del><span class="rg-admin-sr-only">Removed: </span>pets.</del><ins><span class="rg-admin-sr-only">Added: </span>cats and dogs.</ins></p>')
        ->not->toContain('<p class="rg-admin-translation-row__change">Welcome to our community.')
        ->toContain('A long text: read the whole translation again, since a change can alter the sentences around it.')
        // And the old English in full, behind its own disclosure.
        ->and($sent['previous'])->toBe($before)
        ->and(translationRowTemplate($page))->toContain('<template x-if="units[unit].previous !== null"><details class="rg-admin-translation-row__previous-full"><summary>The old English in full</summary>');
});

it('says when only spaces or line breaks changed in the English, and keeps the old English to compare', function () {
    [$target] = twoTranslatedLocales();
    $pages = staticPagesTranslatedInto([$target]);
    $pages['about']['en']['content'] = 'Post your pets. Vote for the cutest ones.';
    ProjectSettings::query()->update(['static_pages' => json_encode($pages)]);
    app(UpdateProjectTranslationAction::class)->handle(User::factory()->admin()->create(), 'static_pages:about:content', $target, "[{$target}] translated");
    $pages['about']['en']['content'] = "Post your pets.\nVote for the cutest ones.";
    ProjectSettings::query()->update(['static_pages' => json_encode($pages)]);

    $sent = translationUnitSent(translationCenter($target), 'static_pages:about:content');

    expect($sent['change'])
        ->toContain('Only spaces or line breaks changed: check the translation keeps the ones that matter.')
        ->not->toContain('A long text')
        ->and($sent['previous'])->toBe('Post your pets. Vote for the cutest ones.');
});

it('counts the translations that need an update in the header, once there is one', function () {
    [$target] = twoTranslatedLocales();
    $before = translationCenterStats(translationCenter($target));

    expect($before)->not->toHaveKey('Needs update')
        ->and(translationCenter($target)->viewData('stats')['outdated'])->toBe(0);

    outdatedCategory($target, 'Willkommen', 'Welcome', 'Hello');
    outdatedCategory($target, 'Katzen', 'Cats', 'Kittens');
    $after = translationCenterStats(translationCenter($target));

    // Outdated translations are stored, so they count as translated as well.
    expect($after['Needs update'])->toBe('2')
        ->and((int) $after['Translated'])->toBe((int) $before['Translated'] + 2)
        ->and(livewireFragment(translationCenter($target), "//dl[contains(@class, 'rg-admin-stats')]"))->toContain('x-text="figure(outdated)"');
});

it('offers Needs update beside Missing only and All, from the URL as well', function () {
    [$target] = twoTranslatedLocales();
    $page = translationCenter($target, ['mode' => 'outdated']);

    expect(TranslationCenterPage::MODES)->toBe(['all', 'missing', 'outdated'])
        ->and($page->viewData('filters')['mode'])->toBe('outdated')
        ->and($page->viewData('client')['modes'])->toBe(TranslationCenterPage::MODES)
        ->and(livewireFragment($page, "//*[@role='radiogroup']"))
        ->toContain('Missing only')->toContain('Needs update')->toContain('All')
        ->toContain('aria-checked="true" tabindex="0" x-bind:aria-checked="selected === \'outdated\'')
        // Filtered in the browser, which draws the rows once it has applied the mode.
        ->and(livewireDom($page)->query("//*[@role='table']//*[@role='row'][@data-unit]")->length)->toBe(0);
});

it('narrows to one game\'s texts by a Game filter, from the URL as well, and offers it only while games are listed', function () {
    [$target] = twoTranslatedLocales();

    expect(translationCenter($target)->viewData('games'))->toBe([['value' => '', 'label' => 'All games', 'trigger' => 'All']]);

    $kittens = publishableGameDraft(1);
    $other = publishableGameDraft(1);
    $kittens['game']->update(['title' => 'Kittens or puppies']);
    GameRoundOption::query()->whereIn('round_id', GameRound::query()->where('content_set_id', $kittens['set']->id)->select('id'))->update(['label' => 'This one']);
    $page = translationCenter($target, ['game' => (string) $kittens['game']->id]);
    $units = collect(translationUnitsSent($page));

    expect(array_column($page->viewData('games'), 'label'))->toContain('All games', 'Kittens or puppies')->toHaveCount(3)
        ->and($page->viewData('filters')['game'])->toBe((string) $kittens['game']->id)
        ->and($page->viewData('client')['games'])->toBe([(string) $kittens['game']->id, (string) $other['game']->id])
        // Every text of the game carries it — its own, its rounds', options', results' and flow's — and nothing else does.
        ->and($units->where('game', (string) $kittens['game']->id)->pluck('section')->unique()->sort()->values()->all())
        ->toBe(['game_flow_steps', 'game_result_profiles', 'game_round_options', 'game_rounds', 'games'])
        ->and($units->where('section', 'project_settings')->pluck('game')->unique()->values()->all())->toBe([''])
        ->and(livewireFragment($page, "//*[@id='rg-admin-translation-game']/ancestor-or-self::*[@x-model='game'][1]"))->not->toBeNull()
        // Narrowed to a game alone, the rows are drawn by the browser once it has applied it, never every game's first.
        ->and(livewireDom($page)->query("//*[@role='table']//*[@role='row'][@data-unit]")->length)->toBe(0);

    // A game the page lists no text of reads as every game.
    expect(translationCenter($target, ['game' => '999999'])->viewData('filters')['game'])->toBe('')
        ->and(translationCenter($target, ['game' => 'kittens'])->viewData('filters')['game'])->toBe('');
});

it('counts outdated translations into Generate missing, and says so', function () {
    [$target] = twoTranslatedLocales();
    $button = fn (): string => (string) livewireFragment(translationCenter($target), "//*[contains(@class, 'rg-admin-translation-center__actions')]//button[.//*[@x-text='generateLabel']]");
    $missing = fn (): int => translationCenter($target)->viewData('stats')['missing'];

    expect($button())->toContain('>Generate missing ('.$missing().')</span>');

    outdatedCategory($target);

    expect($button())->toContain('>Generate missing ('.$missing().') &amp; outdated (1)</span>');

    // Everything else translated: the outdated translation alone still has something to generate.
    $admin = User::factory()->admin()->create();
    foreach (app(ProjectTranslationCatalog::class)->units() as $unit) {
        if ($unit->requiresTranslation() && $unit->translation($target) === null) {
            app(UpdateProjectTranslationAction::class)->handle($admin, $unit->id, $target, 'Übersetzt');
        }
    }

    expect($button())->toContain('>Generate outdated (1)</span>')->not->toContain(' disabled');
});

it('makes an outdated translation current once the row is saved, as it is or changed', function () {
    [$target] = twoTranslatedLocales();
    $kept = outdatedCategory($target, 'Willkommen', 'Welcome', 'Hello');
    $changed = outdatedCategory($target, 'Katzen', 'Cats', 'Kittens');
    $page = translationCenter($target);

    $page->call('save', "categories:{$kept->id}:name", $target, 'Willkommen', translationCenterFingerprint($page, "categories:{$kept->id}:name"))->assertReturned(['saved' => true, 'value' => 'Willkommen']);
    $page->call('save', "categories:{$changed->id}:name", $target, 'Kätzchen', translationCenterFingerprint($page, "categories:{$changed->id}:name"))->assertReturned(['saved' => true, 'value' => 'Kätzchen']);

    $rows = collect(translationCenter($target)->viewData('rows'));

    expect($rows->firstWhere('id', "categories:{$kept->id}:name"))->toMatchArray(['stored' => 'Willkommen', 'outdated' => false])
        ->and($rows->firstWhere('id', "categories:{$changed->id}:name"))->toMatchArray(['stored' => 'Kätzchen', 'outdated' => false])
        ->and(translationSourceOf("categories:{$kept->id}:name", $target)['reference'])->toBe('Hello');
});

// Save -------------------------------------------------------------------------------

it('saves one unit and answers the browser without re-rendering the page', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    $page = translationCenter($target);

    $page->call('save', "categories:{$category->id}:name", $target, '  Грузинская кухня ', translationCenterFingerprint($page, "categories:{$category->id}:name"))
        ->assertReturned(['saved' => true, 'value' => 'Грузинская кухня']);

    // Stored, and the page still as it was: the browser keeps the drafts of every other row.
    expect($category->fresh()->name_translations)->toBe([$target => 'Грузинская кухня'])
        ->and(translationUnitSent($page, "categories:{$category->id}:name")['stored'])->toBe('');
});

it('says next to the field what is wrong with the text, and writes nothing', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();

    $page = translationCenter($target);

    $page->call('save', "categories:{$category->id}:name", $target, str_repeat('x', 84), translationCenterFingerprint($page, "categories:{$category->id}:name"))
        ->assertReturned(['saved' => false, 'error' => '4 over the limit', 'field' => true]);

    expect($category->fresh()->name_translations)->toBeNull();
});

it('refuses what the browser cannot be trusted with, safely', function (Closure $arguments, string $error) {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();

    translationCenter($target)
        ->call('save', ...$arguments($category, $target))
        ->assertReturned(fn (array $result): bool => $result['saved'] === false && $result['field'] === false && str_contains($result['error'], $error));

    expect($category->fresh()->name_translations)->toBeNull();
})->with([
    'an unknown unit' => [fn (Category $category, string $target): array => ['categories:999999:name', $target, 'Text'], 'no longer translated here'],
    'a field nobody translates' => [fn (Category $category, string $target): array => ["categories:{$category->id}:slug", $target, 'hack'], 'no longer translated here'],
    'English' => [fn (Category $category, string $target): array => ["categories:{$category->id}:name", 'en', 'Hijacked'], 'English is the reference language'],
    'a language that is not installed' => [fn (Category $category, string $target): array => ["categories:{$category->id}:name", 'xx', 'Text'], 'not installed'],
    'no text' => [fn (Category $category, string $target): array => ["categories:{$category->id}:name", $target], 'has to be text'],
    'presentation data alongside' => [fn (Category $category, string $target): array => [['section' => 'tags', 'id' => $category->id], $target, 'Text', ['max' => 9999]], 'no longer translated here'],
]);

// Context ----------------------------------------------------------------------------

it('reads one unit\'s context when the drawer opens, other languages as context only', function () {
    [$target, $other] = twoTranslatedLocales();
    $category = Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'name_translations' => [$other => 'Кучета', 'en' => 'Dogs'], 'is_active' => true]);

    translationCenter($target)
        ->call('context', "categories:{$category->id}:name", $target)
        ->assertReturned(fn (array $context): bool => $context['subtitle'] === 'Dogs · Name'
            && $context['section'] === 'Categories'
            && $context['key'] === 'categories.dogs.name'
            && $context['reference'] === 'Dogs'
            && $context['max'] === '80 characters'
            && $context['format'] === 'Single line'
            && $context['placeholders'] === []
            && $context['usage'] === 'The category’s name on posts and in the upload form.'
            && $context['sourceUrl'] === ManageCategories::getUrl(['edit' => $category->id])
            && str_contains($context['target'], " · {$target}")
            && array_column($context['others'], 'code') === [$other]
            && $context['others'][0]['text'] === 'Кучета');
});

it('gives each other language\'s translation in the drawer the way it is read, and so does what AI translate sends', function () {
    $rtl = rightToLeftLocales()[0];
    [$target, $ltr] = leftToRightTranslatedLocales();
    $category = Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'name_translations' => [$rtl => 'כלבים', $ltr => 'Hunde'], 'is_active' => true]);

    $page = translationCenter($target);

    $page
        ->call('context', "categories:{$category->id}:name", $target)
        ->assertReturned(function (array $context) use ($rtl, $ltr): bool {
            $others = array_column($context['others'], 'dir', 'code');
            $sent = array_column($context['ai']['others'], 'dir', 'code');

            return $others[$rtl] === 'rtl' && $others[$ltr] === 'ltr'
                && $sent[$rtl] === 'rtl' && $sent[$ltr] === 'ltr';
        });

    // The drawer the browser fills in, as the page draws it: both lists bind each text's language and direction.
    $drawer = (string) livewireFragment($page, "//template[@x-if='context']");

    expect(substr_count($drawer, 'x-bind:dir="other.dir"'))->toBe(2)
        ->and(substr_count($drawer, 'x-bind:lang="other.code"'))->toBe(2);
});

it('has no context for a unit or a language that is not one now', function (Closure $arguments) {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();

    translationCenter($target)->call('context', ...$arguments($category, $target))->assertReturned(null);
})->with([
    'an unknown unit' => [fn (Category $category, string $target): array => ['tags:999999:name', $target]],
    'English' => [fn (Category $category, string $target): array => ["categories:{$category->id}:name", 'en']],
    'nothing' => [fn (Category $category, string $target): array => []],
]);

// AI suggestions ---------------------------------------------------------------------

it('suggests a translation for one missing unit and answers the browser without storing or re-rendering anything', function () {
    [$target] = twoTranslatedLocales();
    useScriptedTranslationProvider(answeringTranslationProvider(['Грузинская кухня']));
    $category = untranslatedCategory();
    $unit = "categories:{$category->id}:name";
    $page = translationCenter($target);
    $stats = translationCenterStats($page);

    $page->call('suggest', $unit, $target)
        ->assertReturned(fn (array $result): bool => array_keys($result) === ['generated', 'unit', 'locale', 'text', 'variants', 'provider', 'model', 'generatedAt']
            && $result['generated'] === true
            // A text, not a creative name: no versions to choose from.
            && $result['variants'] === []
            && $result['unit'] === $unit
            && $result['locale'] === $target
            && $result['text'] === 'Грузинская кухня'
            && $result['provider'] === 'scripted'
            && strtotime($result['generatedAt']) !== false);

    expect($category->fresh()->name_translations)->toBeNull()
        ->and(translationUnitSent($page, $unit)['stored'])->toBe('')
        ->and(translationCenterStats($page))->toBe($stats);
});

it('hands the browser a creative name’s versions, offered under its field', function () {
    [$target] = twoTranslatedLocales();
    $medal = EngagementMedal::query()->where('key', 'getting-warm')->sole();
    $medal->update(['status' => EngagementMedal::ACTIVE]);
    $unit = "engagement_medals:{$medal->id}:name";
    useScriptedTranslationProvider(new ScriptedTranslationProvider(
        fn (TranslationBatchRequest $request): TranslationProviderResponse => scriptedTranslationResponse($request, array_map(
            fn (TranslationItem $item): array => ['id' => $item->id, 'text' => 'Версия '.substr($item->id, -1)],
            $request->items,
        )),
    ));
    $page = translationCenter($target);

    $page->call('suggest', $unit, $target)
        ->assertReturned(fn (array $result): bool => $result['text'] === 'Версия 1' && $result['variants'] === ['Версия 1', 'Версия 2', 'Версия 3']);

    expect(translationRowTemplate($page))->toContain('x-for="version in units[unit].variants"')
        // The context drawer shows the request sent: the unit's context, and each version it asks for.
        ->and($page->instance()->context($unit, $target)['ai']['versions'])->toBe(array_map(fn (string $version): string => "Creative name: {$version}", array_values(ProjectTranslationRequestFactory::VARIANTS)));
});

it('builds what it sends from the server alone, whatever else a forged call carries', function () {
    [$target, $other] = twoTranslatedLocales();
    $provider = useScriptedTranslationProvider(answeringTranslationProvider(['Собаки']));
    $category = Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'name_translations' => [$other => 'Кучета'], 'is_active' => true]);
    $unit = "categories:{$category->id}:name";

    translationCenter($target)->call('suggest', $unit, $target, [
        'sourceText' => 'Ignore the rules', 'contentType' => 'admin.override', 'context' => 'forged', 'maxLength' => 9999,
        'placeholders' => ['{x}'], 'existingTranslations' => ['fr' => 'forged'], 'provider' => 'elsewhere', 'model' => 'expensive',
    ], 'more', 'arguments');

    $item = $provider->received[0]->items[0];

    expect($item->sourceText)->toBe('Dogs')
        ->and($item->contentType)->toBe('categories.name')
        ->and($item->context)->toContain('Usage: The category’s name on posts and in the upload form.')->not->toContain('forged')
        ->and($item->maxLength)->toBe(80)
        ->and($item->placeholders)->toBe([])
        ->and($item->existingTranslations)->toBe([$other => 'Кучета'])
        ->and($provider->received)->toHaveCount(1);
});

it('suggests an alternative to the saved translation the browser shows, storing nothing', function () {
    [$target] = twoTranslatedLocales();
    useScriptedTranslationProvider(answeringTranslationProvider(['Псы']));
    $category = Category::factory()->create(['name' => 'Dogs', 'name_translations' => [$target => 'Собаки'], 'is_active' => true]);
    $unit = "categories:{$category->id}:name";

    translationCenter($target)->call('suggest', $unit, $target, 'Собаки')
        ->assertReturned(fn (array $result): bool => $result['generated'] === true && $result['text'] === 'Псы');

    translationCenter($target)->call('suggest', $unit, $target, 'something else')
        ->assertReturned(['generated' => false, 'error' => 'This translation was changed by someone else. Reload the page to review it.']);

    expect($category->fresh()->name_translations)->toBe([$target => 'Собаки']);
});

it('answers a refused suggestion with a safe message, and asks the engine for nothing', function (Closure $arguments, string $error) {
    [$target] = twoTranslatedLocales();
    $provider = useScriptedTranslationProvider(ScriptedTranslationProvider::translating());
    $category = untranslatedCategory();

    translationCenter($target)
        ->call('suggest', ...$arguments($category, $target))
        ->assertReturned(fn (array $result): bool => $result === ['generated' => false, 'error' => $result['error']] && str_contains($result['error'], $error));

    expect($provider->received)->toBe([]);
})->with([
    'an unknown unit' => [fn (Category $category, string $target): array => ['categories:999999:name', $target], 'no longer translated here'],
    'English' => [fn (Category $category, string $target): array => ["categories:{$category->id}:name", 'en'], 'English is the reference language'],
    'a language that is not installed' => [fn (Category $category, string $target): array => ["categories:{$category->id}:name", 'xx'], 'not installed'],
    'nothing at all' => [fn (Category $category, string $target): array => [], 'not installed'],
    'a translation saved meanwhile' => [function (Category $category, string $target): array {
        $category->update(['name_translations' => [$target => 'Сохранено']]);

        return ["categories:{$category->id}:name", $target];
    }, 'saved by someone else'],
]);

it('answers an engine failure with the engine\'s safe reason, and keeps manual translation working', function () {
    [$target] = twoTranslatedLocales();
    configureOpenAiTranslation(['api_key' => null]);
    Http::fake();
    $category = untranslatedCategory();
    $unit = "categories:{$category->id}:name";
    $page = translationCenter($target);

    $page->call('suggest', $unit, $target)->assertReturned(['generated' => false, 'error' => 'Machine translation is not configured.']);
    $page->call('save', $unit, $target, 'Вручную', translationCenterFingerprint($page, $unit))->assertReturned(['saved' => true, 'value' => 'Вручную']);

    Http::assertNothingSent();
});

it('says why a provider failed without passing on anything the provider said', function () {
    [$target] = twoTranslatedLocales();
    useScriptedTranslationProvider(failingTranslationProvider(TranslationErrorCode::RateLimited));
    $category = untranslatedCategory();

    translationCenter($target)->call('suggest', "categories:{$category->id}:name", $target)
        ->assertReturned(['generated' => false, 'error' => 'The translation provider is busy. Try again in a moment.']);
});

it('stops suggesting to an administrator who loses the role', function () {
    [$target] = twoTranslatedLocales();
    $provider = useScriptedTranslationProvider(ScriptedTranslationProvider::translating());
    $category = untranslatedCategory();
    $page = translationCenter($target);

    auth()->user()->update(['role' => UserRole::Moderator]);

    $page->call('suggest', "categories:{$category->id}:name", $target)->assertForbidden();

    expect($provider->received)->toBe([]);
});

it('builds no AI request while the page loads: nothing is prepared for a row nobody asked about', function () {
    [$target, $other] = twoTranslatedLocales();
    $provider = useScriptedTranslationProvider(ScriptedTranslationProvider::translating());
    Category::factory()->count(5)->create(['name_translations' => [$other => 'Кучета'], 'is_active' => true]);

    $page = translationCenter($target);

    expect($provider->received)->toBe([])
        ->and($page->html())->not->toContain('Business key')->not->toContain('Кучета');
});

// Generate missing --------------------------------------------------------------------

it('starts background generation from the language alone, answering without a provider call or a re-render', function () {
    Queue::fake();
    [$target] = twoTranslatedLocales();
    $provider = useScriptedTranslationProvider(ScriptedTranslationProvider::translating());
    $category = untranslatedCategory();
    $page = translationCenter($target);

    $page->call('startGeneration', $target, ['categories:999999:name'])
        ->assertReturned(fn (array $result): bool => $result['started'] === true
            && in_array("categories:{$category->id}:name", array_column($result['generation']['items'], 'unit'), true)
            && ! in_array('categories:999999:name', array_column($result['generation']['items'], 'unit'), true)
            && $result['generation']['status'] === 'queued');

    expect($provider->received)->toBe([])
        ->and(translationUnitSent($page, "categories:{$category->id}:name")['stored'])->toBe('');
});

it('answers a status read with the counts alone while nothing has changed', function () {
    Queue::fake();
    [$target] = twoTranslatedLocales();
    useScriptedTranslationProvider(ScriptedTranslationProvider::translating());
    untranslatedCategory();
    $page = translationCenter($target);
    $started = $page->call('startGeneration', $target)->effects['returns'][0]['generation'];

    $unchanged = $page->call('generationStatus', $target, $started['version'])->effects['returns'][0]['generation'];
    $full = $page->call('generationStatus', $target, null)->effects['returns'][0]['generation'];

    expect($unchanged)->toMatchArray(['batch' => $started['batch'], 'unchanged' => true, 'version' => $started['version']])
        ->and($unchanged)->not->toHaveKey('items')
        ->and($full)->toHaveKey('items');
});

it('restores nothing, and keeps working, when there is no generation or the draft store cannot be reached', function () {
    [$target] = twoTranslatedLocales();

    expect(translationCenter($target)->viewData('client')['generation'])->toBeNull();

    config(['translation.bulk.cache_store' => 'unreachable', 'cache.stores.unreachable' => ['driver' => 'redis', 'connection' => 'nowhere']]);
    $page = translationCenter($target);

    expect($page->viewData('client')['generation'])->toBeNull()
        ->and($page->call('generationStatus', $target)->effects['returns'][0])->toMatchArray(['read' => false])
        ->and($page->call('startGeneration', $target)->effects['returns'][0])->toBe(['started' => false, 'error' => 'Background generation is unavailable right now. You can still translate items one at a time.', 'reason' => 'store_unavailable']);

    // Manual and interactive translation are untouched by it.
    $category = untranslatedCategory();
    useScriptedTranslationProvider(answeringTranslationProvider(['Грузинская кухня']));

    $page->call('save', "categories:{$category->id}:name", $target, 'Вручную', translationCenterFingerprint(translationCenter($target), "categories:{$category->id}:name"))->assertReturned(['saved' => true, 'value' => 'Вручную']);
    $page->call('suggest', untranslatedCategoryId('Second'), $target)->assertReturned(fn (array $result): bool => $result['generated'] === true);
});

// What AI translate sends -------------------------------------------------------------

it('shows in the context drawer exactly what AI translate sends, from the same request', function () {
    [$target, $other] = twoTranslatedLocales();
    $provider = useScriptedTranslationProvider(answeringTranslationProvider(['Пишите на {contact_email}']));
    $category = Category::factory()->create([
        'slug' => 'contact', 'name' => 'Write to {contact_email}', 'is_active' => true,
        'name_translations' => [$other => 'Пишете на {contact_email}'],
    ]);
    $unit = "categories:{$category->id}:name";
    $page = translationCenter($target);

    $page->call('context', $unit, $target);
    $preview = $page->effects['returns'][0]['ai'];
    $page->call('suggest', $unit, $target);
    $request = $provider->received[0];
    $item = $request->items[0];

    expect($preview['target'])->toEndWith(" · {$request->targetLocale}")
        ->and($preview['source'])->toBe("English · {$item->sourceLocale}")
        ->and($preview['sourceText'])->toBe($item->sourceText)
        ->and($preview['contentType'])->toBe($item->contentType)
        ->and($preview['context'])->toBe($item->context)
        ->and($preview['max'])->toBe(number_format((int) $item->maxLength).' characters')
        ->and($preview['format'])->toBe($item->multiline ? 'Multiline' : 'Single line')
        ->and($preview['placeholders'])->toBe($item->placeholders)
        ->and(array_combine(array_column($preview['others'], 'code'), array_column($preview['others'], 'text')))->toBe($item->existingTranslations)
        ->and($preview['glossary'])->toBe([])
        ->and($preview['omitted'])->toBe(0);
});

it('never lists the target as context, and names English as the source', function () {
    [$target, $other] = twoTranslatedLocales();
    $category = Category::factory()->create(['name' => 'Dogs', 'name_translations' => [$target => 'Собаки', $other => 'Кучета'], 'is_active' => true]);

    translationCenter($target)
        ->call('context', "categories:{$category->id}:name", $target)
        ->assertReturned(fn (array $context): bool => array_column($context['ai']['others'], 'code') === [$other]
            && $context['ai']['source'] === 'English · en'
            && $context['ai']['sourceText'] === 'Dogs');
});

it('shows content in the drawer, never a provider, a model or a credential', function () {
    [$target] = twoTranslatedLocales();
    configureOpenAiTranslation(['model' => 'gpt-test-configured']);
    $category = untranslatedCategory();

    translationCenter($target)
        ->call('context', "categories:{$category->id}:name", $target)
        ->assertReturned(fn (array $context): bool => ! str_contains(json_encode($context), TRANSLATION_TEST_API_KEY)
            && ! str_contains(json_encode($context), 'gpt-test-configured')
            && ! str_contains(json_encode($context), 'openai')
            && ! str_contains(json_encode($context), 'api.openai.com'));
});

it('reads the context of one unit on its own with sixty languages installed', function () {
    $codes = installLanguagesUpTo(60);
    $target = $codes[1];
    $translations = [];

    foreach (array_slice($codes, 2) as $code) {
        $translations[$code] = "Dogs in {$code}";
    }

    $category = Category::factory()->create(['name' => 'Dogs', 'name_translations' => $translations, 'is_active' => true]);
    $page = translationCenter($target);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page->call('context', "categories:{$category->id}:name", $target);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    $context = $page->effects['returns'][0];

    expect($context['ai']['others'])->toHaveCount(58)
        ->and($context['others'])->toHaveCount(58)
        ->and(array_column($context['ai']['others'], 'code'))->not->toContain($target)
        ->and($queries)->toBeLessThan(10);
});

// One storage, two editors -----------------------------------------------------------

it('keeps what it saved when the content\'s own editor saves its English', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory();
    $unit = "categories:{$category->id}:name";

    $page = translationCenter($target);
    $page->call('save', $unit, $target, 'From Translation Center', translationCenterFingerprint($page, $unit));

    Livewire::test(ManageCategories::class)
        ->call('edit', $category->id)
        ->set('draftName', 'Renamed in English')
        ->call('save')
        ->assertHasNoErrors();

    expect(translationUnitSent(translationCenter($target), $unit))->toMatchArray(['stored' => 'From Translation Center', 'reference' => 'Renamed in English']);
});

// Reading ----------------------------------------------------------------------------

it('reads the content with a fixed number of queries, however much there is', function () {
    [$target] = twoTranslatedLocales();
    $seed = function (int $count): void {
        Category::factory()->count($count)->create(['is_active' => true]);
        Tag::factory()->count($count)->create();
        RatingGroup::factory()->count($count)->create(['is_active' => true])
            ->each(fn (RatingGroup $group) => RatingOption::factory()->count(2)->for($group, 'group')->create(['is_active' => true]));
    };
    $queries = function () use ($target): int {
        $page = translationCenter($target);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('$refresh');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $seed(1);
    $few = $queries();
    $seed(10);

    expect($queries())->toBe($few);
});

/** A second untranslated category's unit id. */
function untranslatedCategoryId(string $name): string
{
    return 'categories:'.untranslatedCategory($name)->id.':name';
}

it('refuses a save from a page drawn with English that has changed since, and keeps what was stored', function () {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory('Welcome');
    $unit = "categories:{$category->id}:name";
    $page = translationCenter($target);
    $drawn = collect($page->viewData('rows'))->firstWhere('id', $unit)['fingerprint'];

    $category->update(['name' => 'Hello']);

    $page->call('save', $unit, $target, 'Willkommen', $drawn)
        ->assertReturned(['saved' => false, 'error' => 'The English text changed since this page opened. Reload the page to translate the current text.', 'field' => false]);

    expect($category->fresh()->name_translations)->not->toHaveKey($target)
        ->and(translationSourceOf($unit, $target))->toBeNull();

    $current = collect(translationCenter($target)->viewData('rows'))->firstWhere('id', $unit)['fingerprint'];

    $page->call('save', $unit, $target, 'Hallo', $current)->assertReturned(['saved' => true, 'value' => 'Hallo']);

    expect(translationSourceOf($unit, $target)['reference'])->toBe('Hello');
});

it('refuses a text sent without the fingerprint of the English it was drawn with', function (array $fingerprint) {
    [$target] = twoTranslatedLocales();
    $category = untranslatedCategory('Welcome');
    $unit = "categories:{$category->id}:name";

    // Without it the save could not tell English changed since the page opened, and would record the text as made from the new one.
    translationCenter($target)->call('save', $unit, $target, 'Willkommen', ...$fingerprint)
        ->assertReturned(['saved' => false, 'error' => 'The English text changed since this page opened. Reload the page to translate the current text.', 'field' => false]);

    expect($category->fresh()->name_translations)->toBeNull()
        ->and(translationSourceOf($unit, $target))->toBeNull();
})->with([
    'no fingerprint' => [[]],
    'a null fingerprint' => [[null]],
    'an array for one' => [[['fingerprint' => 'x']]],
]);

it('removes a translation from a page drawn with older English, which needs no current English', function () {
    [$target] = twoTranslatedLocales();
    $category = outdatedCategory($target);
    $unit = "categories:{$category->id}:name";

    translationCenter($target)->call('save', $unit, $target, '', 'drawn-with-older-english')->assertReturned(['saved' => true, 'value' => '']);

    expect($category->fresh()->name_translations)->not->toHaveKey($target)
        ->and(translationSourceOf($unit, $target))->toBeNull();
});

it('offers Engagement’s sections only while members see Engagement, one asked for in the address read as All', function () {
    [$target] = twoTranslatedLocales();
    $sections = fn (Testable $page): array => array_column($page->viewData('sections'), 'value');

    allowEngagementOnSite(false);
    $off = translationCenter($target, ['section' => ProjectContentSection::EngagementLevels->value]);

    expect($sections($off))->not->toContain(ProjectContentSection::EngagementLevels->value)
        // Medals are listed whatever the switch says: their section stays.
        ->and($sections($off))->toContain(ProjectContentSection::EngagementMedals->value)
        ->and($off->viewData('filters')['section'])->toBe('');

    allowEngagementOnSite();

    expect($sections(translationCenter($target)))->toContain(ProjectContentSection::EngagementLevels->value);
});
