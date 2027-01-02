<?php

use App\Models\User;

/** Waits until the sign-in has landed on a page with the signed-in header. */
function waitForSignedInPage(mixed $page): void
{
    waitForScript($page, 'document.querySelector(\'[data-testid="header-auth-actions"]\') !== null');
}

it('keeps the logo and toggle search in landscape mobile', function () {
    $page = visit(route('feed'))
        ->resize(844, 390)
        ->assertVisible('[data-testid="site-brand"]')
        ->assertVisible('[data-testid="mobile-search-trigger"]')
        ->assertMissing('[data-testid="app-header-search"]')
        ->click('[data-testid="mobile-search-trigger"]')
        ->assertVisible('[data-testid="mobile-search-row"]')
        ->assertVisible('[data-testid="mobile-search-submit"]')
        ->type('[data-testid="mobile-search-row"] input[name="search"]', 'landscape query')
        ->click('[data-testid="mobile-search-submit"]')
        ->assertQueryStringHas('search', 'landscape query')
        ->assertVisible('[data-testid="mobile-search-clear"]');

    $page
        ->click('[data-testid="mobile-search-clear"]')
        ->assertQueryStringMissing('search');
});

it('clears an active search from the desktop search field', function () {
    visit(route('feed', ['search' => 'desktop query']))
        ->resize(1280, 800)
        ->assertVisible('[data-testid="app-header-search"]')
        ->assertVisible('[data-testid="desktop-search-clear"]')
        ->click('[data-testid="desktop-search-clear"]')
        ->assertQueryStringMissing('search');
});

it('keeps the desktop header distributed across its full width', function () {
    $page = visit(route('feed'))->resize(1440, 900);

    waitForViewportSize($page, 1440, 900);

    $page->assertVisible('[data-testid="site-brand"]')
        ->assertVisible('[data-testid="app-header-search"]')
        ->assertVisible('[data-testid="desktop-header-theme"]');

    $geometry = $page->script(<<<'JS'
        (() => {
            const brand = document.querySelector('[data-testid="site-brand"]').getBoundingClientRect();
            const search = document.querySelector('[data-testid="app-header-search"]').getBoundingClientRect();
            const rightmostAction = document.querySelector('[data-testid="desktop-header-theme"]').getBoundingClientRect();

            return {
                brandLeft: Math.round(brand.left),
                searchLeft: Math.round(search.left),
                searchRight: Math.round(search.right),
                rightmostActionLeft: Math.round(rightmostAction.left),
                rightmostActionRight: Math.round(rightmostAction.right),
                viewport: window.innerWidth,
            };
        })()
    JS);

    expect($geometry['brandLeft'])->toBeLessThanOrEqual(24)
        ->and($geometry['searchLeft'])->toBeGreaterThanOrEqual(400)
        ->and($geometry['rightmostActionLeft'])->toBeGreaterThan($geometry['searchRight'])
        ->and($geometry['rightmostActionRight'])->toBeGreaterThanOrEqual($geometry['viewport'] - 24);
});

it('keeps authenticated desktop header actions aligned to the right', function () {
    User::factory()->create([
        'email' => 'desktop-header@rateguru.test',
    ]);

    $page = continueWithEmail(visit(route('login')), 'desktop-header@rateguru.test', 'password', 'page')
        ->type('[data-testid="login-password"]', 'password')
        ->click('[data-testid="login-submit"]')
        ->resize(1440, 900);

    waitForSignedInPage($page);
    waitForViewportSize($page, 1440, 900);

    $page->assertVisible('[data-testid="site-brand"]')
        ->assertVisible('[data-testid="app-header-search"]')
        ->assertVisible('[data-testid="header-user-menu-trigger"]');

    $geometry = $page->script(<<<'JS'
        (() => {
            const search = document.querySelector('[data-testid="app-header-search"]').getBoundingClientRect();
            const userMenu = document.querySelector('[data-testid="header-user-menu-trigger"]').getBoundingClientRect();

            return {
                searchLeft: Math.round(search.left),
                searchRight: Math.round(search.right),
                userMenuLeft: Math.round(userMenu.left),
                userMenuRight: Math.round(userMenu.right),
                viewport: window.innerWidth,
            };
        })()
    JS);

    expect($geometry['searchLeft'])->toBeGreaterThanOrEqual(400)
        ->and($geometry['userMenuLeft'])->toBeGreaterThan($geometry['searchRight'])
        ->and($geometry['userMenuRight'])->toBeGreaterThanOrEqual($geometry['viewport'] - 36);
});

it('keeps mobile search beside authenticated actions and opens an eighty five percent menu', function () {
    User::factory()->create([
        'email' => 'mobile-header@rateguru.test',
    ]);

    $page = continueWithEmail(visit(route('login')), 'mobile-header@rateguru.test', 'password', 'page')
        ->type('[data-testid="login-password"]', 'password')
        ->click('[data-testid="login-submit"]')
        ->resize(844, 390);

    waitForSignedInPage($page);
    waitForViewportSize($page, 844, 390);

    $headerGap = $page->script(<<<'JS'
        (() => {
            const search = document.querySelector('[data-testid="mobile-search-trigger"]').getBoundingClientRect();
            const actions = document.querySelector('[data-testid="header-auth-actions"]').getBoundingClientRect();

            return Math.round(actions.left - search.right);
        })()
    JS);

    expect($headerGap)->toBeGreaterThanOrEqual(0)
        ->and($headerGap)->toBeLessThanOrEqual(8);

    $page
        ->resize(390, 844)
        ->click('[data-testid="mobile-nav-trigger"]')
        ->assertVisible('[data-testid="mobile-nav-panel"]')
        ->assertVisible('[data-testid="mobile-nav-theme"] [data-testid="theme-toggle"]')
        ->assertVisible('[data-testid="mobile-nav-content-mode"] [data-testid="content-mode-toggle"]');

    $drawerGeometry = $page->script(<<<'JS'
        (() => {
            const drawer = document.querySelector('[data-testid="mobile-nav-panel"]').getBoundingClientRect();

            return {
                width: Math.round(drawer.width),
                expected: Math.round(window.innerWidth * 0.85),
            };
        })()
    JS);

    expect(abs($drawerGeometry['width'] - $drawerGeometry['expected']))->toBeLessThanOrEqual(1);
});

it('keeps the focus in the open mobile menu and gives it back to the menu button when it closes', function () {
    $page = visit(route('feed'))->resize(390, 844);

    $page->click('[data-testid="mobile-nav-trigger"]')
        ->assertVisible('[data-testid="mobile-nav-panel"]');

    waitForScript($page, "document.querySelector('[data-testid=\"mobile-nav-panel\"]').contains(document.activeElement)");

    $page->keys(':focus', 'Escape');

    waitForScript($page, 'document.activeElement?.dataset.testid', 'mobile-nav-trigger');
});

it('closes the content mode list in the mobile menu on Escape, keeping the menu open, then the menu on the next', function () {
    $page = visit(route('feed'))->resize(390, 844);
    $toggle = '[data-testid="mobile-nav-content-mode"] [data-testid="content-mode-toggle"]';

    $page->click('[data-testid="mobile-nav-trigger"]')
        ->assertVisible('[data-testid="mobile-nav-panel"]')
        ->click($toggle);

    waitForScript($page, "document.querySelector('{$toggle}').getAttribute('aria-expanded')", 'true');

    $page->keys($toggle, 'Escape');

    waitForScript($page, "document.querySelector('{$toggle}').getAttribute('aria-expanded')", 'false');
    waitForScript($page, "document.activeElement === document.querySelector('{$toggle}')");
    // The menu itself never saw that Escape: it is still open, not closing.
    expect($page->script('Alpine.$data(document.querySelector(\'[data-testid="mobile-nav-trigger"]\')).mobileNavOpen'))->toBeTrue();

    $page->keys(':focus', 'Escape');

    waitForScript($page, 'document.activeElement?.dataset.testid', 'mobile-nav-trigger');
});

it('gives the focus back to the content mode button once a mode is chosen from its list', function () {
    $page = visit(route('feed'))->resize(390, 844);
    $toggle = '[data-testid="mobile-nav-content-mode"] [data-testid="content-mode-toggle"]';

    $page->click('[data-testid="mobile-nav-trigger"]')
        ->assertVisible('[data-testid="mobile-nav-panel"]')
        ->click($toggle);

    waitForScript($page, "document.querySelector('{$toggle}').getAttribute('aria-expanded')", 'true');

    $page->click('[data-testid="mobile-nav-content-mode"] [data-testid="content-mode-choice-sfw"]');

    waitForScript($page, "document.querySelector('{$toggle}').getAttribute('aria-expanded')", 'false');
    waitForScript($page, "document.activeElement === document.querySelector('{$toggle}')");
    // The header's switcher shows it too, once it is kept.
    waitForScript($page, "[...document.querySelectorAll('[data-testid=\"content-mode-current\"]')].map((mode) => mode.textContent.trim()).join()", 'SFW,SFW');
});

it('still shows the mode chosen on a page once the visitor comes back to it', function () {
    $page = visit('/')->resize(1440, 900);
    $shown = "[...document.querySelectorAll('[data-testid=\"content-mode-current\"]')].map((mode) => mode.textContent.trim()).join()";

    $page->click('[data-testid="app-header"] [data-testid="content-mode-toggle"]');
    $page->click('[data-testid="app-header"] [data-testid="content-mode-choice-sfw"]');
    waitForScript($page, $shown, 'SFW,SFW');

    // By a link Livewire follows itself, and back: the page is the one it kept.
    $page->script("window.Livewire.navigate('/about')");
    waitForScript($page, "location.pathname === '/about' && document.querySelector('[data-testid=\"feed-page\"]') === null");
    $page->script('history.back()');
    waitForScript($page, "location.pathname === '/' && document.querySelector('[data-testid=\"feed-page\"]') !== null");

    waitForScript($page, $shown, 'SFW,SFW');
});
