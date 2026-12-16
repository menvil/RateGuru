<?php

/*
 * The sign-in screens move the focus to a step's first field once the step is
 * on screen (rgFocusWhenShown, resources/js/email-first.js). A busy phone shows
 * a step late, so the field is looked for again for about a second — and the
 * focus is never taken back from a field the person is already typing in, which
 * would send the rest of what they type into the first field.
 */

/** A form on the feed's page with a field that waits hidden, and another, as a step's fields are. */
function focusFixture(mixed $page): void
{
    $page->script(<<<'JS'
        () => {
            const form = document.createElement('form');
            form.innerHTML = '<input id="rg-late" style="display:none"><input id="rg-typing"><input id="rg-left">';
            document.body.append(form);
            window.__rgWaited = false;
        }
        JS);
}

/** Lets the helper's retries run their course: past the second it looks for a field in. */
function afterTheRetries(mixed $page): void
{
    $page->script('() => { window.setTimeout(() => { window.__rgWaited = true; }, 1300); }');
    waitForScript($page, 'window.__rgWaited', true, 5.0);
}

it('never takes the focus back from a field the person is typing in, however late the field it waits for shows', function () {
    $page = visit(route('feed'));
    focusFixture($page);

    $page->script(<<<'JS'
        () => {
            window.rgFocusWhenShown(document.getElementById('rg-late'));
            document.getElementById('rg-typing').focus();
            window.setTimeout(() => { document.getElementById('rg-late').style.display = ''; }, 150);
        }
        JS);
    afterTheRetries($page);

    expect($page->script('document.activeElement.id'))->toBe('rg-typing');
    $page->assertNoJavaScriptErrors();
});

it('focuses a field that shows only after a busy half second', function () {
    $page = visit(route('feed'));
    focusFixture($page);

    $page->script(<<<'JS'
        () => {
            window.rgFocusWhenShown(document.getElementById('rg-late'));
            window.setTimeout(() => { document.getElementById('rg-late').style.display = ''; }, 600);
        }
        JS);
    afterTheRetries($page);

    expect($page->script('document.activeElement.id'))->toBe('rg-late');
});

it('moves on from a field of the step just left, hidden now, that still holds the focus', function () {
    $page = visit(route('feed'));
    focusFixture($page);

    $page->script(<<<'JS'
        () => {
            const left = document.getElementById('rg-left');
            left.focus();
            left.style.display = 'none';
            window.rgFocusWhenShown(document.getElementById('rg-late'));
            window.setTimeout(() => { document.getElementById('rg-late').style.display = ''; }, 100);
        }
        JS);
    afterTheRetries($page);

    expect($page->script('document.activeElement.id'))->toBe('rg-late');
});

it('leaves the focus in a field outside the form the person started typing in, a search box say', function () {
    $page = visit(route('feed'));
    focusFixture($page);

    $page->script(<<<'JS'
        () => {
            const outside = document.createElement('input');
            outside.id = 'rg-outside';
            document.body.append(outside);
            window.rgFocusWhenShown(document.getElementById('rg-late'));
            outside.focus();
            window.setTimeout(() => { document.getElementById('rg-late').style.display = ''; }, 150);
        }
        JS);
    afterTheRetries($page);

    expect($page->script('document.activeElement.id'))->toBe('rg-outside');
});
