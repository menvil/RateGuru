<?php

use App\Enums\EngagementSignal;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Engagement → Signals in a real browser: the search and the group filter
 * narrowing the rows the page already has, kept in the address, and the
 * table scrolling inside its card at every width, never the page.
 */
beforeEach(function () {
    actingAs(User::factory()->admin()->create());
});

function visitEngagementSignals(string $url, int $width = 1440): mixed
{
    $page = visit($url)->resize($width, 900);

    waitForScript($page, "!! document.querySelector('.rg-admin-screen__body')?._x_dataStack && document.fonts.status === 'loaded'");

    return $page;
}

/** How many signal rows show, and what the address and the count say. */
function engagementSignalsScreen(mixed $page): array
{
    return $page->script("(() => ({ shown: [...document.querySelectorAll('[data-search]')].filter((row) => getComputedStyle(row).display !== 'none').length, count: document.querySelector('.rg-admin-toolbar__count').textContent.trim(), search: location.search }))()");
}

it('narrows the rows by a search and a group, keeps both in the address, and clears them', function () {
    $total = count(EngagementSignal::cases());
    $page = visitEngagementSignals('/admin/engagement/signals');

    expect(engagementSignalsScreen($page))->toMatchArray(['shown' => $total, 'count' => "{$total} of {$total} signals", 'search' => '']);

    $page->type('#rg-admin-engagement-signals-search', 'duel');
    waitForScript($page, "location.search === '?q=duel'");

    expect(engagementSignalsScreen($page))->toMatchArray(['shown' => 5, 'count' => "5 of {$total} signals"]);

    $page->click('#rg-admin-engagement-signals-group');
    // All groups, Account, Content, Recognition, then Games.
    $page->click('#rg-admin-engagement-signals-group-menu [role=menuitemradio]:nth-child(5)');
    waitForScript($page, "location.search === '?q=duel&group=games'");

    // No game signal mentions a duel: the empty state offers to clear both.
    expect(engagementSignalsScreen($page)['shown'])->toBe(0);
    $page->assertSee('No signal matches these filters');

    $page->click('Clear filters');
    waitForScript($page, "location.search === ''");

    expect(engagementSignalsScreen($page)['shown'])->toBe($total);
    $page->assertNoJavaScriptErrors();
});

it('opens on the search and group the address names', function () {
    $page = visitEngagementSignals('/admin/engagement/signals?group=duels');

    expect(engagementSignalsScreen($page))->toMatchArray(['shown' => 5, 'count' => '5 of '.count(EngagementSignal::cases()).' signals']);
});

it('fits every width without the page scrolling sideways, the table scrolling in its own card', function () {
    $page = visitEngagementSignals('/admin/engagement/signals');

    foreach ([1440, 1280, 1024, 768, 390] as $width) {
        resizeAndSettle($page, $width, 900);

        $screen = $page->script(<<<'JS'
            (() => {
                const scroller = document.querySelector('.rg-admin-table__scroll')
                const card = document.querySelector('.rg-admin-table').getBoundingClientRect()

                return {
                    overflow: document.documentElement.scrollWidth > window.innerWidth,
                    cardInside: card.left >= 0 && Math.round(card.right) <= window.innerWidth,
                    tableScrolls: scroller.scrollWidth > scroller.clientWidth,
                }
            })()
        JS);

        expect($screen['overflow'])->toBeFalse("the page scrolls sideways at {$width}")
            ->and($screen['cardInside'])->toBeTrue("the card leaves the screen at {$width}");

        // Too narrow for its columns, the table scrolls in its card. Whether it just fits at a desktop's width depends
        // on the browser's fonts, so that is not asserted.
        if ($width <= 1024) {
            expect($screen['tableScrolls'])->toBeTrue("the table at {$width}");
        }
    }
});
