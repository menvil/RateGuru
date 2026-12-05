<?php

use App\Filament\Pages\ProjectSettingsPage;
use App\Models\ProjectSettings;
use App\Models\User;
use Livewire\Livewire;

it('renders the static pages in project settings', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->withQueryParams(['tab' => 'pages'])
        ->test(ProjectSettingsPage::class)
        ->assertSee('Static pages')
        ->assertSee('About')
        ->assertSee('Privacy')
        ->assertSee('Terms')
        ->assertSee('Contact');
});

it('lets an admin update the English content of a static page, keeping its translations', function () {
    $pages = config('static-pages.defaults');
    $locale = translatedLocales()[0];
    $pages['contact'][$locale] = ['content' => 'Write to us (translated).'];
    ProjectSettings::factory()->create(['static_pages' => $pages]);
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(ProjectSettingsPage::class)
        ->set('data.static_pages.contact.en.content', 'New contact text.')
        ->call('save')
        ->assertHasNoErrors();

    $settings = ProjectSettings::findOrFail(1);

    expect($settings->static_pages['contact']['en'])->toBe(['content' => 'New contact text.'])
        ->and($settings->static_pages['contact'][$locale])->toBe(['content' => 'Write to us (translated).']);
});

it('shows the English content of each page as the project stores it, empty where it has none', function () {
    // The form is not filled in from config/static-pages.php: a page the
    // project has no English text for shows as empty.
    $pages = config('static-pages.defaults');
    unset($pages['about']['en']);
    ProjectSettings::factory()->create(['static_pages' => $pages]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ProjectSettingsPage::class)
        ->assertSet('data.static_pages.privacy.en', ['content' => $pages['privacy']['en']['content']])
        ->assertSet('data.static_pages.about.en', ['content' => null]);
});

it('edits no page title: there is no title input, and a page saves without one', function () {
    // A page's title is application text (ui.page_titles). A title stored
    // before then stays in the row as it was: never shown, never edited.
    $pages = config('static-pages.defaults');
    $pages['about']['en']['title'] = 'A title stored before';
    ProjectSettings::factory()->create(['static_pages' => $pages]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->withQueryParams(['tab' => 'pages', 'page' => 'about'])
        ->test(ProjectSettingsPage::class)
        ->assertSeeHtml('wire:model="data.static_pages.about.en.content"')
        ->assertDontSeeHtml('.en.title')
        ->assertDontSeeHtml('rg-admin-settings-page-title')
        ->assertDontSee('A title stored before')
        ->assertSet('data.static_pages.about.en', ['content' => $pages['about']['en']['content']])
        ->set('data.static_pages.about.en.content', 'Who we are.')
        // Nothing the form does not validate is saved, a title sent beside the content included.
        ->set('data.static_pages.about.en.title', 'A title sent with the save')
        ->call('save')
        ->assertHasNoErrors();

    expect(ProjectSettings::findOrFail(1)->static_pages['about']['en'])->toEqual(['title' => 'A title stored before', 'content' => 'Who we are.']);
});

it('requires the English text of a page', function () {
    // English is what every other language falls back to, and nothing falls
    // back for English.
    ProjectSettings::factory()->create(['static_pages' => config('static-pages.defaults')]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ProjectSettingsPage::class)
        ->set('data.static_pages.privacy.en.content', '')
        ->call('save')
        ->assertHasErrors(['data.static_pages.privacy.en.content']);

    expect(ProjectSettings::findOrFail(1)->static_pages['privacy']['en']['content'])
        ->toBe(config('static-pages.defaults.privacy.en.content'));
});
