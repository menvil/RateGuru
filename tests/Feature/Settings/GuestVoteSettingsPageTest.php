<?php

use App\Filament\Pages\ProjectSettingsPage;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Votes\GuestVoteSettings;
use Livewire\Livewire;

/*
 * Settings → Guest votes: off until an administrator switches it on, the numbers the dialog opens at typed as a
 * line and kept as a list.
 */

beforeEach(fn () => $this->actingAs(User::factory()->admin()->create()));

it('runs an installation that never saved the settings on the defaults, switched off', function () {
    ProjectSettings::factory()->create();

    expect(app(ProjectSettingsManager::class)->current()->guestVotes())->toEqual(GuestVoteSettings::fromArray([]))
        ->and(GuestVoteSettings::DEFAULTS['enabled'])->toBeFalse();
});

it('shows the tab with what the settings hold', function () {
    ProjectSettings::factory()->create(['guest_votes' => ['enabled' => true, 'open_after' => [3, 10]]]);

    $this->get(ProjectSettingsPage::getUrl(['tab' => 'guest_votes']))
        ->assertOk()
        ->assertSee('Guests can vote')
        ->assertSee('Mark a waiting vote with +1')
        ->assertSee('Only when the bar is tapped')
        ->assertSee('Keep a guest’s waiting votes for');

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->assertSet('data.guest_votes.enabled', true)
        ->assertSet('data.guest_votes.open_after', '3, 10');
});

it('saves the guest votes, the numbers as a list in order', function () {
    ProjectSettings::factory()->create();

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.enabled', true)
        ->set('data.guest_votes.mark_waiting', false)
        ->set('data.guest_votes.open_after', '10, 5, 5')
        ->set('data.guest_votes.keep_days', 5)
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->assertSet('data.guest_votes.open_after', '5, 10');

    expect(ProjectSettings::query()->sole()->guest_votes)->toMatchArray([
        'enabled' => true,
        'mark_waiting' => false,
        'open_after' => [5, 10],
        'keep_days' => 5,
    ]);
});

it('refuses no numbers to open at while the dialog opens after some votes, and on a tap neither checks nor changes them', function () {
    ProjectSettings::factory()->create();

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.open_after', 'soon')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.guest_votes.open_after']);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.open_after', '')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.guest_votes.open_after' => 'required']);

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.open_window', GuestVoteSettings::OPEN_ON_TAP)
        ->set('data.guest_votes.open_after', str_repeat('soon ', 30))
        ->dispatch('save-project-settings')
        ->assertHasNoErrors();

    expect(ProjectSettings::query()->sole()->guest_votes['open_window'])->toBe(GuestVoteSettings::OPEN_ON_TAP)
        ->and(app(ProjectSettingsManager::class)->current()->guestVotes()->openAfter)->toBe([3, 10]);
});

it('refuses days to keep outside their range', function () {
    ProjectSettings::factory()->create();

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.keep_days', 31)
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.guest_votes.keep_days']);
});

it('refuses a number the dialog cannot open at, and more numbers than it keeps, rather than dropping them unsaid', function () {
    ProjectSettings::factory()->create();

    foreach (['3, abc, 10', '3, 0', '3, 500', '1, 2, 3, 4, 5, 6'] as $typed) {
        Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
            ->set('data.guest_votes.open_after', $typed)
            ->dispatch('save-project-settings')
            ->assertHasErrors(['data.guest_votes.open_after']);
    }

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.open_after', '10; 3 3')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->assertSet('data.guest_votes.open_after', '3, 10');

    // Five different numbers at most, however often one is typed.
    Livewire::test(ProjectSettingsPage::class, ['tab' => 'guest_votes'])
        ->set('data.guest_votes.open_after', '3, 3, 3, 3, 3, 4, 03')
        ->dispatch('save-project-settings')
        ->assertHasNoErrors()
        ->assertSet('data.guest_votes.open_after', '3, 4');
});
