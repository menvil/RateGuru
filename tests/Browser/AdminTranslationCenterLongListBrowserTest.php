<?php

use App\Filament\Pages\TranslationCenterPage;
use App\Models\Tag;

/*
 * A long list in Translation Center, in a real browser. The server sends every
 * unit as data and the browser draws the rows the filters show fifty at a
 * time: the first ones as the page opens, the next ones as the list is
 * scrolled or tabbed near its end, or with Show more. Every row stays
 * reachable all the same — searched, counted, linked to and moved on to with
 * Save & next whether it is drawn yet or not.
 */

/** How many rows are drawn, how many the filters show, what the table tells a screen reader and what Show more says. */
function translationRowsDrawn(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const more = document.querySelector('.rg-admin-translation-center__more')

            return {
                drawn: document.querySelectorAll('[role="table"] [role="row"][data-unit]').length,
                shown: Alpine.$data(document.querySelector('.rg-admin-translation-center')).shown,
                rowcount: document.querySelector('[role="table"]').getAttribute('aria-rowcount'),
                more: getComputedStyle(more).display === 'none' ? null : more.innerText.trim(),
            }
        })()
    JS);
}

/** Every unit the page lists, in its order, drawn or not. */
function translationOrder(mixed $page): array
{
    return $page->script("Alpine.\$data(document.querySelector('.rg-admin-translation-center')).order");
}

/** The id of one row's field, the row drawn or not: every row's field is named after its place in the list. */
function translationFieldIdOf(mixed $page, string $unit): string
{
    return (string) $page->script(sprintf("Alpine.\$data(document.querySelector('.rg-admin-translation-center')).units[%s].dom + '-field'", json_encode($unit)));
}

beforeEach(function () {
    setUpTranslationCenterScreen($this);
    // Ninety tags more and one to look for, after them: a list of some hundred and twenty rows, three draws long.
    Tag::factory()->count(90)->create(['name_translations' => null]);
    $this->zebra = Tag::factory()->create(['slug' => 'zebra-crossing', 'name' => 'Zebra crossing', 'name_translations' => null]);
});

afterEach(fn () => removeCatalogScratchDirectory($this));

it('draws the first fifty rows, the next ones as the list is scrolled near its end, and counts every row for a screen reader', function () {
    $page = visitTranslationCenter('/admin/translation-center', 1440, 900);
    $shown = count(translationOrder($page));

    expect($shown)->toBeGreaterThan(100)
        ->and(translationRowsDrawn($page))->toBe(['drawn' => 50, 'shown' => $shown, 'rowcount' => (string) ($shown + 1), 'more' => "Show 50 more · 50 of {$shown} shown"])
        // The first fifty in the list's order, each row counted in its place.
        ->and(translationScreen($page)['rows'])->toBe(array_slice(translationOrder($page), 0, 50))
        ->and($page->script("document.querySelectorAll('[role=\"row\"][data-unit]')[49].getAttribute('aria-rowindex')"))->toBe('51')
        // The header counts the language, drawn or not.
        ->and(translationScreen($page)['count'])->toBe("{$shown} of {$shown} items");

    $page->script('window.scrollTo(0, document.documentElement.scrollHeight)');
    waitForScript($page, "document.querySelectorAll('[role=\"table\"] [role=\"row\"][data-unit]').length", 100);

    $page->script('window.scrollTo(0, document.documentElement.scrollHeight)');
    waitForScript($page, "document.querySelectorAll('[role=\"table\"] [role=\"row\"][data-unit]').length", $shown);

    expect(translationRowsDrawn($page))->toMatchArray(['drawn' => $shown, 'more' => null])
        ->and(translationScreen($page)['rows'])->toBe(translationOrder($page))
        ->and(translationScreen($page)['overflow'])->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('searches every row, drawn or not, and draws the first ones again once the search is cleared', function () {
    $zebra = ($this->unit)($this->zebra);
    $page = visitTranslationCenter('/admin/translation-center', 1440, 900);
    $shown = count(translationOrder($page));
    watchLivewireUpdates($page);

    expect(array_search($zebra, translationOrder($page), true))->toBeGreaterThan(50)
        ->and(translationScreen($page)['rows'])->not->toContain($zebra);

    $page->typeSlowly('#rg-admin-translation-search', 'Zebra cross', 30);
    eventually(fn () => expect(translationScreen($page))->toMatchArray(['rows' => [$zebra], 'count' => "1 of {$shown} items"])
        ->and(translationRowsDrawn($page)['more'])->toBeNull());

    $page->clear('#rg-admin-translation-search');
    eventually(fn () => expect(translationRowsDrawn($page))->toMatchArray(['drawn' => 50, 'shown' => $shown]));

    // A request that is not sent has no event to wait for: this is long enough for a
    // field bound to the server to have sent one, past Livewire's 150 ms debounce.
    proveNothingHappensFor($page, 0.3, 'a request to Livewire');

    expect(livewireUpdatesSinceWatching($page))->toBe(['fetches' => 0, 'requests' => 0, 'sameDocument' => true]);
});

it('draws fifty more with Show more, and hands focus to the first of them', function () {
    $page = visitTranslationCenter('/admin/translation-center', 1440, 900);
    $order = translationOrder($page);

    // Pressed where it is, without scrolling the list to it first.
    $page->script("document.querySelector('.rg-admin-translation-center__more button').click()");
    waitForScript($page, 'document.activeElement?.id', translationFieldIdOf($page, $order[50]));

    expect(translationRowsDrawn($page)['drawn'])->toBe(100)
        ->and($page->script("document.activeElement.closest('[role=\"row\"]').dataset.unit"))->toBe($order[50]);
});

it('goes on with Tab from the last row drawn into the next one', function () {
    $page = visitTranslationCenter('/admin/translation-center', 1440, 900);
    $order = translationOrder($page);

    // The last focusable control of the fiftieth row: its AI translate, Save being disabled with nothing typed.
    $page->script(sprintf("[...document.querySelectorAll('[data-unit=\"%s\"] .rg-admin-translation-row__actions button')].filter((button) => ! button.disabled && getComputedStyle(button).display !== 'none').at(-1).focus()", $order[49]));
    waitForScript($page, "document.activeElement?.closest('[role=\"row\"]')?.dataset.unit", $order[49]);
    $page->keys(':focus', 'Tab');

    waitForScript($page, "document.activeElement?.closest('[role=\"row\"]')?.dataset.unit", $order[50]);

    expect(translationRowsDrawn($page)['drawn'])->toBeGreaterThanOrEqual(100);
});

it('moves Save & next on from the last row drawn to the next one, drawing it first', function () {
    $page = visitTranslationCenter('/admin/translation-center', 1440, 900);
    $order = translationOrder($page);
    $tag = Tag::query()->findOrFail((int) explode(':', $order[49])[1]);
    $next = translationFieldIdOf($page, $order[50]);

    expect($order[49])->toStartWith('tags:');

    // Typed without focusing the field and without scrolling to it: either would draw the next rows already.
    $page->script(sprintf("(() => { const field = document.querySelector('[data-unit=\"%s\"] input'); field.value = 'Метка'; field.dispatchEvent(new Event('input', { bubbles: true })) })()", $order[49]));
    waitForTranslationDraft($page, $order[49], 'Метка');

    // The save answered by the server, its reply held back on its way: the next row is not drawn yet.
    holdLivewireReplies($page, TranslationCenterPage::class, 'save');
    clickRowButton($page, $order[49], 'Save & next');
    waitForScript($page, 'window.answeredLivewireReplies()', 1);

    expect(translationRowsDrawn($page)['drawn'])->toBe(50)
        ->and($page->script("document.getElementById('{$next}') === null"))->toBeTrue();

    // With the reply, Save & next draws the next rows and focuses the first of them.
    $page->script('window.releaseLivewireReplies()');
    waitForScript($page, 'document.activeElement?.id', $next);

    expect(translationRowsDrawn($page)['drawn'])->toBe(100)
        ->and($tag->fresh()->name_translations)->toBe([$this->target => 'Метка'])
        ->and(translationRowState($page, $order[49])['state'])->toBe(['Saved']);
});

it('opens a link to a row past the first fifty on it, drawn, focused and marked', function () {
    $zebra = ($this->unit)($this->zebra);
    $page = visitTranslationCenter("/admin/translation-center?locale={$this->target}&unit=".rawurlencode($zebra), 1440, 900);

    waitForScript($page, "document.activeElement?.closest('[role=\"row\"]')?.dataset.unit", $zebra);

    expect(translationScreen($page)['search'])->toBe("?locale={$this->target}")
        ->and($page->script("document.querySelector('.rg-admin-translation-row--linked')?.dataset.unit"))->toBe($zebra)
        ->and($page->script("(() => { const box = document.querySelector('[data-unit=\"{$zebra}\"]').getBoundingClientRect(); return box.top >= 0 && box.bottom <= window.innerHeight })()"))->toBeTrue();
});
