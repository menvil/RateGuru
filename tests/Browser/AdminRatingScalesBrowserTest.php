<?php

use App\Models\ProjectSettings;
use App\Models\RatingScale;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * A question's regional scales in a real browser: the drawer's ruler, its
 * handles moved with the arrow keys and dragged, each by a tenth of one of
 * the question's own options, saved as moved; and the map, which says how
 * one vote for the option picked counts in every other scale.
 *
 * One kind of page per test: the test server reads the top bar's actions
 * from the first page it drew.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    actingAs(User::factory()->admin()->create());

    $this->group = ratingQuestionWithOwnOptions(10);
    $this->scale = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F']);
});

it('moves a bound with the arrow keys and by dragging, a tenth at a time, and saves it as moved', function () {
    $page = visitAdminEditor("/admin/rating-groups/{$this->group->id}/edit");

    $page->script("document.querySelector('[data-testid=\"edit-rating-scale-{$this->scale->id}\"]').click()");
    waitForScript($page, "document.querySelectorAll('.rg-admin-scales__handle').length", 5);

    // The first bound, at 1.67, three tenths to the right: it lands on the tenths, at 2.
    $page->keys('#rg-admin-scale-handle-0', ['ArrowRight', 'ArrowRight', 'ArrowRight']);
    waitForScript($page, "document.querySelectorAll('.rg-admin-scales__option-stretch')[0].textContent", '0–2');
    waitForScript($page, "document.querySelectorAll('.rg-admin-scales__option-stretch')[1].textContent", '2–3.3');

    // The second bound dragged to 4.5 on the track of ten.
    $page->script(<<<'JS'
        (() => {
            const handle = document.querySelectorAll('.rg-admin-scales__handle')[1]
            const box = document.querySelector('.rg-admin-scales__track').getBoundingClientRect()
            const at = (value) => ({ clientX: box.left + box.width * value / 10, clientY: box.top + 10, bubbles: true, pointerId: 1 })
            handle.dispatchEvent(new PointerEvent('pointerdown', at(3.3)))
            window.dispatchEvent(new PointerEvent('pointermove', at(4)))
            window.dispatchEvent(new PointerEvent('pointermove', at(4.5)))
            window.dispatchEvent(new PointerEvent('pointerup', at(4.5)))
        })()
    JS);
    waitForScript($page, "document.querySelectorAll('.rg-admin-scales__option-stretch')[1].textContent", '2–4.5');
    // It can't pass the next bound: dragged past 5, it stops a tenth before it.
    $page->script(<<<'JS'
        (() => {
            const handle = document.querySelectorAll('.rg-admin-scales__handle')[1]
            const box = document.querySelector('.rg-admin-scales__track').getBoundingClientRect()
            const at = (value) => ({ clientX: box.left + box.width * value / 10, clientY: box.top + 10, bubbles: true, pointerId: 1 })
            handle.dispatchEvent(new PointerEvent('pointerdown', at(4.5)))
            window.dispatchEvent(new PointerEvent('pointermove', at(7)))
            window.dispatchEvent(new PointerEvent('pointerup', at(7)))
        })()
    JS);
    waitForScript($page, "document.querySelectorAll('.rg-admin-scales__option-stretch')[1].textContent", '2–4.9');

    $page->script("document.querySelector('[data-testid=\"save-rating-scale\"]').click()");
    waitForScript($page, "document.getElementById('rg-admin-rating-scale-drawer') === null");

    expect($this->scale->fresh()->currentOptions()->pluck('range_to')->all())->toBe([2.0, 4.9, 5.0, 6.6667, 8.3333, 10.0]);
});

it('says on the map how one vote for the option picked counts in every other scale', function () {
    $page = visitAdminEditor("/admin/rating-groups/{$this->group->id}/edit");

    waitForScript($page, "document.querySelector('[data-testid=\"rating-scale-map\"]') !== null");
    $page->script(<<<'JS'
        [...document.querySelectorAll('[data-testid="rating-scale-map"] .rg-admin-scales__ruler')][1].querySelectorAll('button')[4].click()
    JS);

    waitForScript($page, "document.querySelector('.rg-admin-scales__caption-title').textContent", 'One vote for Europe «E» counts as');
    expect($page->script("document.querySelector('.rg-admin-scales__caption-row').textContent.replace(/\\s+/g, ' ').trim()"))
        ->toBe('Own options 7 0.2 · 8 0.6 · 9 0.2');
});

it('keeps the page from scrolling sideways on a phone with the drawer open', function () {
    $page = visitAdminEditor("/admin/rating-groups/{$this->group->id}/edit", 390);

    $page->script("document.querySelector('[data-testid=\"edit-rating-scale-{$this->scale->id}\"]').click()");
    waitForScript($page, "document.querySelectorAll('.rg-admin-scales__handle').length", 5);

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse()
        ->and(RatingScale::query()->count())->toBe(1);
});
