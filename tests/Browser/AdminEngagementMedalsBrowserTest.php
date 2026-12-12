<?php

use App\Models\EngagementCollection;
use App\Models\EngagementMedal;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Engagement → Medals in a real browser: the list and a medal's tabs at every
 * width without the page scrolling sideways; and the condition built in the
 * condition editor reaching the medal's draft — Save live — and the medal as
 * saved, through the binding between the editor and its screen.
 */
beforeEach(function () {
    actingAs(User::factory()->admin()->create());
});

it('fits every width without the page scrolling sideways', function (string $url) {
    $page = visitAdminEditor($url);

    foreach ([1440, 1024, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse("the page scrolls sideways at {$width} on {$url}");
    }

    $page->assertNoJavaScriptErrors();
})->with(['/admin/engagement/medals', '/admin/engagement/medals/voter', '/admin/engagement/medals/voter?tab=condition', '/admin/engagement/medals/against-crowd?tab=condition']);

it('saves the condition built in the editor with the medal', function () {
    $page = visitAdminEditor('/admin/engagement/medals/game-on?tab=condition');

    waitForScript($page, "document.querySelector('[data-condition-editor] .rg-admin-condition__summary')?.textContent.includes('Game completed: at least once, all time')");
    expect(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);

    $page->select('#rg-admin-condition-0-count', 'count');
    waitForScript($page, "document.querySelector('[data-condition-editor] .rg-admin-condition__summary')?.textContent.includes('Game completed: count at least 1, all time')");
    $page->select('#rg-admin-condition-0-period', 'week');
    waitForScript($page, "document.querySelector('[data-condition-editor] .rg-admin-condition__summary')?.textContent.includes('this week')");
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim() !== ''");

    expect(adminEditorTopBar($page))->toMatchArray(['unsaved' => true, 'save' => true]);

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'Saved Game On.');

    expect(EngagementMedal::query()->where('key', 'game-on')->sole()->parsedCondition()->describe())->toBe('Game completed: count at least 1, this week.');

    $page->assertNoJavaScriptErrors();
});

it('opens the collections from the list, and moves one', function () {
    $page = visitAdminEditor('/admin/engagement/medals');

    $page->click('Collections');
    waitForScript($page, "document.getElementById('rg-admin-engagement-collections-title')?.textContent.trim()", 'Collections');

    $page->click('button[aria-label="Move Loyalty up"]');
    waitForScript($page, "document.querySelector('button[aria-label=\"Move Loyalty up\"]')?.disabled", true);

    expect(EngagementCollection::query()->orderBy('position')->pluck('key')->take(2)->all())->toBe(['loyalty', 'welcome']);

    $page->assertNoJavaScriptErrors();
});
