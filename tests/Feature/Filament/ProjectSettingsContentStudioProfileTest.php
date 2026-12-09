<?php

use App\Filament\Pages\ProjectSettingsPage;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\StudioAi\StudioProjectProfile;
use Livewire\Livewire;

/*
 * What the site is, as Content Studio's generation is told it: written in
 * Project settings, saved trimmed, none when left empty — the neutral line
 * standing in — and never written back by a save that did not change it.
 */
beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
    ProjectSettings::factory()->create(['site_name' => 'Tits Guru']);
});

it('saves the site profile trimmed, and the generation reads it with the site\'s name in it', function () {
    Livewire::test(ProjectSettingsPage::class, ['tab' => 'features'])
        ->assertSee('Content Studio')
        ->assertSeeHtml('data-testid="settings-content-studio-profile"')
        ->assertSeeHtml('placeholder="'.e(StudioProjectProfile::NEUTRAL).'"')
        ->set('data.content_studio_profile', "  {site} is an adult photo-rating site.\n")
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->assertSet('data.content_studio_profile', '{site} is an adult photo-rating site.');

    expect(ProjectSettings::query()->sole()->content_studio_profile)->toBe('{site} is an adult photo-rating site.')
        ->and(StudioProjectProfile::current()->text)->toBe('Tits Guru is an adult photo-rating site. '.StudioProjectProfile::VERIFIED_ADULTS);
});

it('saves none when the profile is emptied, so the neutral line stands in', function () {
    ProjectSettings::query()->sole()->update(['content_studio_profile' => 'Something.']);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'features'])
        ->set('data.content_studio_profile', '   ')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors();

    expect(ProjectSettings::query()->sole()->content_studio_profile)->toBeNull()
        ->and(StudioProjectProfile::current()->text)->toBe('Tits Guru is a photo-rating site where people post photos, rate them and comment. '.StudioProjectProfile::VERIFIED_ADULTS);
});

it('keeps a profile to two thousand characters, and saves nothing longer', function () {
    Livewire::test(ProjectSettingsPage::class, ['tab' => 'features'])
        ->set('data.content_studio_profile', str_repeat('a', StudioProjectProfile::MAX_CHARS + 1))
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.content_studio_profile']);

    expect(ProjectSettings::query()->sole()->content_studio_profile)->toBeNull();
});

it('never writes back a profile it did not change, so one saved since is kept', function () {
    $page = Livewire::test(ProjectSettingsPage::class);
    ProjectSettings::query()->sole()->update(['content_studio_profile' => 'Saved elsewhere.']);

    $page->set('data.site_name', 'Pawrank')->dispatch('save-project-settings')->assertHasNoErrors();

    expect(ProjectSettings::query()->sole()->content_studio_profile)->toBe('Saved elsewhere.');
});

it('adds the adults\' sentence to the profile of Content Studio\'s own media with no setting at all, and to a member\'s post only once checked', function () {
    expect(StudioProjectProfile::current())->adultsConfirmed->toBeTrue()
        ->text->toBe('Tits Guru is a photo-rating site where people post photos, rate them and comment. '.StudioProjectProfile::VERIFIED_ADULTS)
        ->and(StudioProjectProfile::current(true))->adultsConfirmed->toBeTrue()
        ->text->toEndWith(' '.StudioProjectProfile::VERIFIED_ADULTS)
        ->and(StudioProjectProfile::current(false))->adultsConfirmed->toBeFalse()
        ->text->toBe('Tits Guru is a photo-rating site where people post photos, rate them and comment.');
});
