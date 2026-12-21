<?php

use App\Models\EngagementXpGroup;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Engagement → Levels and XP in a real browser: each tab at every width
 * without the page scrolling sideways, its tables scrolling inside their
 * card; a value stepped making Save live, and Save writing it — measured from
 * the page the browser built.
 */
beforeEach(function () {
    actingAs(User::factory()->admin()->create());
});

it('fits every width without the page scrolling sideways, each table scrolling in its own card', function (string $tab) {
    $page = visitAdminEditor('/admin/engagement/levels'.($tab === 'actions' ? '' : "?tab={$tab}"));

    foreach ([1440, 1024, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        $screen = $page->script(<<<'JS'
            (() => {
                const cards = [...document.querySelectorAll('.rg-admin-screen__body .rg-admin-table, .rg-admin-screen__body .rg-admin-card')]
                const scroller = document.querySelector('.rg-admin-table__scroll')

                return {
                    overflow: document.documentElement.scrollWidth > window.innerWidth,
                    cardsInside: cards.length > 0 && cards.every((card) => card.getBoundingClientRect().left >= 0 && Math.round(card.getBoundingClientRect().right) <= window.innerWidth),
                    tableScrolls: scroller === null ? null : scroller.scrollWidth > scroller.clientWidth,
                }
            })()
        JS);

        expect($screen['overflow'])->toBeFalse("the page scrolls sideways on {$tab} at {$width}")
            ->and($screen['cardsInside'])->toBeTrue("a card leaves the screen on {$tab} at {$width}");

        // A table wider than a phone scrolls inside its card.
        if ($screen['tableScrolls'] !== null) {
            expect($screen['tableScrolls'])->toBe($width === 390, "the table on {$tab} at {$width}");
        }
    }

    $page->assertNoJavaScriptErrors();
})->with(['actions', 'games', 'duels', 'levels']);

it('makes Save live once a value is stepped, and saves it', function () {
    $page = visitAdminEditor('/admin/engagement/levels');

    expect(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false]);

    $page->click('button[aria-label="Increase voted on a post xp"]');
    // Its words and its showing change a moment apart: both are waited for.
    waitForScript($page, "(() => { const unsaved = document.querySelector('.rg-admin-topbar__unsaved'); return unsaved.textContent.trim() === '1 unsaved change' && getComputedStyle(unsaved).display !== 'none' })()");

    expect(adminEditorTopBar($page))->toBe(['unsaved' => true, 'discard' => true, 'save' => true])
        ->and($page->script("document.getElementById('rg-admin-engagement-levels-xp-vote-cast').value"))->toBe('2');

    // A limit of 0 says it is none.
    $page->type('#rg-admin-engagement-levels-limit-comment-kept', '0');
    waitForScript($page, "document.querySelector('#rg-admin-engagement-levels-limit-comment-kept').closest('.rg-admin-stepper-field__row').querySelector('.rg-admin-stepper-field__unit').textContent.trim()", 'No limit');

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'XP rules saved. They apply from now on; XP already given stays.');
    waitForScript($page, "getComputedStyle(document.querySelector('.rg-admin-topbar__unsaved')).display === 'none'");

    expect(adminEditorTopBar($page))->toBe(['unsaved' => false, 'discard' => false, 'save' => false])
        ->and(xpRule('vote.cast')->xp)->toBe(2)
        ->and(xpRule('comment.kept')->daily_limit)->toBeNull();

    $page->assertNoJavaScriptErrors();
});

it('keeps a value typed on one tab while another is open, and saves both', function () {
    $page = visitAdminEditor('/admin/engagement/levels?tab=games');

    $page->click('button[aria-label="Increase daily cap from games and duels"]');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()", '1 unsaved change');

    $page->click('.rg-admin-tab[href$="?tab=levels"]');
    waitForScript($page, "document.querySelector('.rg-admin-tab[aria-current=\"page\"]')?.textContent.trim()", 'Site levels');
    $page->type('#rg-admin-engagement-levels-name-2', 'Scout');
    waitForScript($page, "document.querySelector('.rg-admin-topbar__unsaved').textContent.trim()", '2 unsaved changes');

    $page->click('.rg-admin-topbar__editor .rg-admin-button--primary');
    waitForScript($page, "document.querySelector('.rg-admin-toast .rg-admin-toast__text')?.textContent.trim()", 'XP rules saved. They apply from now on; XP already given stays.');

    expect(EngagementXpGroup::query()->where('key', 'games')->value('daily_cap'))->toBe(301)
        ->and(siteLevelStep(2)->name)->toBe('Scout');
});
