<?php

use App\Livewire\Theme\ThemeSwitcher;
use App\Models\ProjectSettings;
use App\Models\User;

it('renders the theme switcher on the feed as one button, where a guest and a member alike have it: the header and the drawer', function () {
    $guest = $this->get(route('feed'))->assertSee('data-testid="theme-switcher"', false)->getContent();
    $member = $this->actingAs(User::factory()->create())->get(route('feed'))->getContent();

    foreach ([$guest, $member] as $page) {
        expect(substr_count($page, 'data-testid="theme-toggle"'))->toBe(2)
            ->and(substr_count($page, 'data-testid="desktop-header-theme"'))->toBe(1)
            ->and($page)->toContain('data-testid="mobile-nav-theme"')
            ->and($page)->not->toContain('data-testid="theme-option-');
    }

    // The member's account menu holds none: from the profile link on it is links only.
    $menu = substr($member, strpos($member, 'data-testid="header-user-menu"'), strpos($member, 'data-testid="header-profile-link"') - strpos($member, 'data-testid="header-user-menu"'));
    expect($menu)->not->toContain('theme')
        ->and(strpos($member, 'data-testid="desktop-header-theme"'))->toBeLessThan(strpos($member, 'data-testid="header-user-menu-trigger"'));
});

it('turns the theme the page shows the other way, light or dark, worked out on the page when pressed, and names the theme in use', function (string $preference, string $label) {
    Livewire\Livewire::actingAs(User::factory()->create(['theme_preference' => $preference]))
        ->test(ThemeSwitcher::class)
        ->assertSet('preference', $preference)
        ->assertSee('data-theme-current="'.$preference.'"', false)
        ->assertSee('wire:key="theme-toggle"', false)
        ->assertSee("document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark'", false)
        // The theme in use, by the page's data-theme: a sun, or a moon in the dark.
        ->assertSee('[[data-theme=dark]_&]:hidden', false)
        ->assertSee('[[data-theme=dark]_&]:block', false)
        ->assertSee('aria-label="'.$label.'"', false)
        ->assertSee('data-label-light="Theme: Light"', false)
        ->assertSee('data-label-dark="Theme: Dark"', false)
        // Every button on the page names the theme the page shows: as it starts, whatever the server's label
        // (a guest's choice kept in the browser), and once it changes, the pressed button and the others.
        ->assertSee('x-init="$el.title = $el.ariaLabel = $el.dataset[document.documentElement.dataset.theme === \'dark\' ? \'labelDark\' : \'labelLight\']"', false)
        ->assertDontSee('data-chosen', false)
        ->assertSee('x-on:rg-theme-applied.window="$el.title = $el.ariaLabel = $el.dataset[document.documentElement.dataset.theme === \'dark\' ? \'labelDark\' : \'labelLight\']"', false);
})->with([
    // Following the device, the page names the theme it shows.
    'system' => ['system', 'Theme'],
    'light' => ['light', 'Theme: Light'],
    'dark' => ['dark', 'Theme: Dark'],
]);

it('keeps the theme just chosen', function () {
    Livewire\Livewire::test(ThemeSwitcher::class)
        ->assertSet('preference', 'system')
        ->call('setThemePreference', 'dark')
        ->assertSet('preference', 'dark')
        ->assertSee('data-theme-current="dark"', false);
});

it('draws the button 40px in the header and the drawer\'s size there', function (string $layout, string $size) {
    Livewire\Livewire::test(ThemeSwitcher::class, ['layout' => $layout])->assertSee($size, false);
})->with([
    'the header' => ['header', 'size-10 rounded-rgControl'],
    'the drawer' => ['compact', 'size-8 rounded-rgSm'],
]);

it('shows a theme chosen in another switcher on the page', function () {
    $other = Livewire\Livewire::test(ThemeSwitcher::class, ['layout' => 'compact'])->assertSet('preference', 'system');

    Livewire\Livewire::test(ThemeSwitcher::class)
        ->call('setThemePreference', 'dark')
        ->assertDispatched('theme-preference-changed', preference: 'dark');

    $other->dispatch('theme-preference-changed', preference: 'dark')->assertSet('preference', 'dark');

    // Something that is no theme changes nothing.
    $other->dispatch('theme-preference-changed', preference: 'neon')->assertSet('preference', 'dark');
});

it('mounts with user preference for authenticated user', function () {
    $user = User::factory()->create(['theme_preference' => 'light']);

    Livewire\Livewire::actingAs($user)
        ->test(ThemeSwitcher::class)
        ->assertSet('preference', 'light');
});

it('marks the project\'s default theme for someone who chose none, as the page applies it', function (?User $who) {
    ProjectSettings::factory()->create(['default_theme' => 'light']);

    ($who === null ? Livewire\Livewire::test(ThemeSwitcher::class) : Livewire\Livewire::actingAs($who)->test(ThemeSwitcher::class))
        ->assertSet('preference', 'light');
})->with([
    'a guest' => [null],
    'a member with no choice saved' => [fn () => User::factory()->create(['theme_preference' => null])],
]);

it('tells the browser whether the theme on the page is one the account saved', function (?string $saved, string $source) {
    ProjectSettings::factory()->create(['default_theme' => 'dark']);

    $this->actingAs(User::factory()->create(['theme_preference' => $saved]))
        ->get(route('feed'))
        ->assertSee('data-theme-source="'.$source.'"', false);
})->with([
    'a saved choice' => ['light', 'user'],
    'no choice saved' => [null, 'default'],
    'a stored value that is no choice' => ['purple', 'default'],
]);

it('keeps in the browser only a theme the visitor chose, and follows the system theme once System is chosen on the page', function () {
    $navigated = file_get_contents(resource_path('js/app.js'));
    $bootstrap = file_get_contents(resource_path('js/theme-bootstrap.js'));

    // The navigation handler applies the theme without storing it.
    expect(preg_match("/livewire:navigated', function \\(\\) \\{(.*?)\\n\\}\\);/s", $navigated, $handler))->toBe(1)
        ->and($handler[1])->toContain('rgApplyTheme(pref)')
        ->not->toContain('rgSetTheme')
        ->not->toContain('localStorage.setItem');

    // The system theme is listened to whatever the first preference was.
    expect($bootstrap)->not->toContain("if (preference === 'system' && window.matchMedia)")
        ->toContain("root.dataset.themePreference === 'system'");
});
