<?php

use App\Models\Post;
use App\Models\User;

use function Pest\Laravel\actingAs;

it('theme switcher is visible on the feed page', function () {
    visit(route('feed'))
        ->assertVisible('[data-testid="desktop-header-theme"] [data-testid="theme-switcher"]')
        ->assertVisible('[data-testid="desktop-header-theme"] [data-testid="theme-cycle"]');
});

it('moves the theme round with the header\'s one button: light, dark, system', function () {
    $cycle = '[data-testid="desktop-header-theme"] [data-testid="theme-cycle"]';

    // From the system theme, which the headless browser shows light.
    $page = visit(route('feed'))->click($cycle);
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'light');
    $page->assertAttributeContains('html[lang]', 'data-theme', 'light');

    $page->click($cycle);
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'dark');
    $page->assertAttributeContains('html[lang]', 'data-theme', 'dark');

    $page->click($cycle);
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'system');
});

it('shows a guest the theme they chose, after a reload too, in every switcher on the page', function () {
    $page = visit(route('feed'));
    $pressed = fn (string $option): string => "[...document.querySelectorAll('[data-testid=\"theme-option-{$option}\"]')].map((button) => button.getAttribute('aria-pressed')).join(',')";

    $page->click('[data-testid="desktop-header-theme"] [data-testid="theme-cycle"]');
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'light');
    $page->click('[data-testid="desktop-header-theme"] [data-testid="theme-cycle"]');
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'dark');

    $page->navigate(route('feed'));

    waitForScript($page, $pressed('dark'), 'true');
    waitForScript($page, "document.querySelector('[data-testid=\"theme-cycle\"]').dataset.themeNext", 'system');

    expect($page->script($pressed('system')))->toBe('false');
});

it('marks a guest\'s theme in every switcher after a page reached through a navigate link too', function () {
    $post = Post::factory()->published()->create();
    $page = visit(route('feed'));
    $pressed = fn (string $option): string => "[...document.querySelectorAll('[data-testid=\"theme-option-{$option}\"]')].map((button) => button.getAttribute('aria-pressed')).join(',')";

    // Pressed twice at once, before the server answers the first: two steps on.
    $page->script("const cycle = document.querySelector('[data-testid=\"desktop-header-theme\"] [data-testid=\"theme-cycle\"]'); cycle.click(); cycle.click()");
    waitForScript($page, 'document.documentElement.dataset.themePreference', 'dark');

    // The author's profile, reached as a reader reaches it: no full page load.
    $page->script("document.querySelector('a[wire\\\\:navigate][href=\"".route('profile.show', $post->user->public_username)."\"]').click()");
    waitForScript($page, 'location.pathname', parse_url(route('profile.show', $post->user->public_username), PHP_URL_PATH));

    waitForScript($page, $pressed('dark'), 'true');
    waitForScript($page, "document.querySelector('[data-testid=\"theme-cycle\"]').dataset.themeNext", 'system');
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
