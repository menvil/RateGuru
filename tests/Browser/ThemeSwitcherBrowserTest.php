<?php

use App\Models\Post;
use App\Models\User;

use function Pest\Laravel\actingAs;

it('theme switcher is visible on the feed page', function () {
    visit(route('feed'))
        ->assertVisible('[data-testid="desktop-header-theme"] [data-testid="theme-switcher"]')
        ->assertVisible('[data-testid="desktop-header-theme"] [data-testid="theme-toggle"]');
});

it('turns the theme the other way with each press, from the device\'s own at first', function () {
    $toggle = '[data-testid="desktop-header-theme"] [data-testid="theme-toggle"]';

    // The headless browser's device prefers light, so the page starts light.
    $page = visit(route('feed'))->assertAttributeContains('html[lang]', 'data-theme', 'light')->click($toggle);
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'dark');
    $page->assertAttributeContains('html[lang]', 'data-theme', 'dark');

    $page->click($toggle);
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'light');
    $page->assertAttributeContains('html[lang]', 'data-theme', 'light');
    waitForScript($page, "document.querySelector('{$toggle}').dataset.themeCurrent", 'light');
});

it('names the theme just chosen on every button on the page, the pressed one and the drawer\'s', function () {
    $labels = "[...document.querySelectorAll('[data-testid=\"theme-toggle\"]')].map((button) => button.getAttribute('aria-label')).join(',')";
    $page = visit(route('feed'));

    waitForScript($page, $labels, 'Theme: Light,Theme: Light');

    // Turned off from the server too: the labels change on the page itself, at the press.
    gateLivewireRequests($page);
    $page->script('window.livewireGate.hold = true');
    $page->click('[data-testid="desktop-header-theme"] [data-testid="theme-toggle"]');

    waitForScript($page, $labels, 'Theme: Dark,Theme: Dark');
    $page->script('window.releaseLivewire()');
});

it('shows a guest the theme they chose, after a reload too, in every switcher on the page', function () {
    $page = visit(route('feed'));
    $shown = "[...document.querySelectorAll('[data-testid=\"theme-toggle\"]')].map((button) => button.dataset.themeCurrent).join(',')";

    $page->click('[data-testid="desktop-header-theme"] [data-testid="theme-toggle"]');
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'dark');

    $page->navigate(route('feed'));

    // The header's button and the drawer's.
    waitForScript($page, $shown, 'dark,dark');
});

it('marks a guest\'s theme in every switcher after a page reached through a navigate link too', function () {
    $post = Post::factory()->published()->create();
    $page = visit(route('feed'));
    $shown = "[...document.querySelectorAll('[data-testid=\"theme-toggle\"]')].map((button) => button.dataset.themeCurrent).join(',')";

    // Pressed twice at once, before the server answers the first: there and back.
    $page->script("const toggle = document.querySelector('[data-testid=\"desktop-header-theme\"] [data-testid=\"theme-toggle\"]'); toggle.click(); toggle.click()");
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'light');

    // The author's profile, reached as a reader reaches it: no full page load.
    $page->script("document.querySelector('a[wire\\\\:navigate][href=\"".route('profile.show', $post->user->public_username)."\"]').click()");
    waitForScript($page, 'location.pathname', parse_url(route('profile.show', $post->user->public_username), PHP_URL_PATH));

    waitForScript($page, $shown, 'light,light');
});

it('lets the theme saved to the account outrank the one the browser kept, on a load and after a navigate link', function () {
    $user = User::factory()->create(['theme_preference' => 'dark']);
    $post = Post::factory()->published()->create();
    $profile = route('profile.show', $post->user->public_username);
    actingAs($user);
    $page = visit(route('feed'));

    // The browser kept another choice, from a guest or another account.
    $page->script("localStorage.setItem('rateguru.theme.preference', 'light')");
    $page->navigate(route('feed'));

    waitForScript($page, 'document.documentElement.dataset.theme', 'dark');
    waitForScript($page, "localStorage.getItem('rateguru.theme.preference')", 'dark');

    $page->script("localStorage.setItem('rateguru.theme.preference', 'light')");
    $page->script("document.querySelector('a[wire\\\\:navigate][href=\"{$profile}\"]').click()");
    waitForScript($page, 'location.pathname', parse_url($profile, PHP_URL_PATH));

    waitForScript($page, 'document.documentElement.dataset.themePreference', 'dark');
    waitForScript($page, 'document.documentElement.dataset.theme', 'dark');
});

it('gives a signed-in member the theme button in the header row where a guest has it, saved to the account when pressed', function () {
    $member = User::factory()->create(['theme_preference' => 'light']);
    actingAs($member);
    $toggle = '[data-testid="desktop-header-theme"] [data-testid="theme-toggle"]';
    $page = visit(route('feed'))->resize(1440, 900)->assertVisible($toggle);

    // In the row with the avatar, not in the menu behind it.
    expect($page->script("document.querySelector('[data-testid=\"header-user-menu\"] [data-testid=\"theme-toggle\"]') === null"))->toBeTrue()
        ->and($page->script("document.querySelector('{$toggle}').getBoundingClientRect().right <= document.querySelector('[data-testid=\"header-user-menu-trigger\"]').getBoundingClientRect().left"))->toBeTrue();

    $page->click($toggle);
    waitForScript($page, 'document.documentElement.dataset.theme', 'dark');
    waitForScript($page, "document.querySelector('{$toggle}').dataset.themeCurrent", 'dark');

    expect($member->fresh()->theme_preference)->toBe('dark');
});
