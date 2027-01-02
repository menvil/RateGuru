<?php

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

/** The theme buttons of a page, one per place it draws them. */
function themeButtonsOn(string $html): array
{
    preg_match_all('/<button(?=[^>]*data-testid="theme-toggle")[^>]*>/s', $html, $found);

    return $found[0];
}

it('names the theme the page applies until the page names the one it shows, with both names for it to choose from', function (string $preference, string $label) {
    $this->blade('<x-theme-switcher :preference="$preference" />', ['preference' => $preference])
        ->assertSee('title="'.$label.'"', false)
        ->assertSee('aria-label="'.$label.'"', false)
        ->assertSee('data-label-light="Theme: Light"', false)
        ->assertSee('data-label-dark="Theme: Dark"', false)
        // The theme in use, by the page's data-theme: a sun, or a moon in the dark.
        ->assertSee('[[data-theme=dark]_&]:hidden', false)
        ->assertSee('[[data-theme=dark]_&]:block', false);
})->with([
    // Following the device, the page names the theme it shows.
    'system' => ['system', 'Theme'],
    'light' => ['light', 'Theme: Light'],
    'dark' => ['dark', 'Theme: Dark'],
]);

it('draws the button 40px in the header and the drawer\'s size there', function (string $layout, string $size) {
    $this->blade('<x-theme-switcher preference="dark" :layout="$layout" />', ['layout' => $layout])->assertSee($size, false);
})->with([
    'the header' => ['header', 'size-10 rounded-rgControl'],
    'the drawer' => ['compact', 'size-8 rounded-rgSm'],
]);

it('names on every button of a page the member\'s own theme, or the project\'s default for someone who chose none', function (?User $who, string $label) {
    ProjectSettings::factory()->create(['default_theme' => 'light']);

    $buttons = themeButtonsOn(($who === null ? $this : $this->actingAs($who))->get(route('feed'))->getContent());

    expect($buttons)->toHaveCount(2)
        ->each->toContain('aria-label="'.$label.'"');
})->with([
    'a guest' => [null, 'Theme: Light'],
    'a member with no choice saved' => [fn () => User::factory()->create(['theme_preference' => null]), 'Theme: Light'],
    'a member who chose' => [fn () => User::factory()->create(['theme_preference' => 'dark']), 'Theme: Dark'],
]);

it('sends a member\'s choice to their account, and a guest\'s nowhere: it stays in the browser', function () {
    expect(themeButtonsOn($this->get(route('feed'))->getContent()))->each->not->toContain('data-keep-at')
        ->and(themeButtonsOn($this->actingAs(User::factory()->create())->get(route('feed'))->getContent()))->each->toContain('data-keep-at="/account/theme"');
});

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
