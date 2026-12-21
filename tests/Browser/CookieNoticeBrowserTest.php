<?php

use App\Models\Post;
use Tests\Browser\Support\ImageFixtures;

/*
 * The home page's cookie notice in a real browser: where it stands on a phone
 * as the phone is turned, measured from the page the browser built, and that
 * it lets go of the page once wire:navigate takes the page away.
 */

afterEach(function () {
    ImageFixtures::cleanup();
});

/** Where the floating notice stands now, beside the feed column it measures its room by. */
function cookieNoticeLayout(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const notice = document.querySelector('[data-testid="cookie-notice"]')
            const box = notice.getBoundingClientRect()
            const feed = document.querySelector('[data-feed-column]').getBoundingClientRect()

            return {
                room: Alpine.$data(notice).room,
                left: Math.round(box.left),
                right: Math.round(box.right),
                width: Math.round(box.width),
                height: Math.round(box.height),
                bottom: Math.round(window.innerHeight - box.bottom),
                feed: Math.round(feed.left),
            }
        })()
    JS);
}

it('moves the cookie notice into the room beside the feed when a phone is turned sideways, and back when it is turned upright', function () {
    // An upright photo and no text wider than it: on a phone on its side the feed is then no wider than its
    // photos, which leaves room beside it.
    Post::factory()->published()->create(['title' => 'Upright Photo', 'description' => null, 'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::PORTRAIT_9X16)->id]);

    $page = resizeAndSettle(visit(route('feed')), 390, 844)->assertSee('Upright Photo');
    waitForScript($page, "getComputedStyle(document.querySelector('[data-testid=\"cookie-notice\"]')).display !== 'none'");
    $upright = cookieNoticeLayout($page);

    // Upright: one slim line in the bottom corner, no room beside a feed as wide as the screen.
    expect($upright['room'])->toBeNull()
        ->and($upright['left'])->toBe(6)
        ->and($upright['bottom'])->toBe(6)
        ->and($upright['height'])->toBeLessThanOrEqual(40);

    resizeAndSettle($page, 844, 390);
    waitForScript($page, "Alpine.\$data(document.querySelector('[data-testid=\"cookie-notice\"]')).room !== null");
    $sideways = cookieNoticeLayout($page);

    // On its side: in the room left of the feed, as wide as that room allows, never over the feed.
    expect($sideways['room'])->toBeGreaterThanOrEqual(180)
        ->and($sideways['left'])->toBe(6)
        ->and($sideways['width'])->toBe($sideways['room'] - 12)
        ->and($sideways['right'])->toBeLessThanOrEqual($sideways['feed']);

    resizeAndSettle($page, 390, 844);
    waitForScript($page, "Alpine.\$data(document.querySelector('[data-testid=\"cookie-notice\"]')).room === null");

    // Upright again: drawn as it was, nothing of the room beside the feed left on it.
    expect(cookieNoticeLayout($page))->toBe($upright);

    $page->assertNoJavaScriptErrors();
});

it('lets go of the feed it measures once wire:navigate takes the page away', function () {
    $page = resizeAndSettle(visit(route('feed')), 390, 844);
    $notice = "document.querySelector('[data-testid=\"cookie-notice\"]')";
    waitForScript($page, "!! window.Livewire && {$notice}?._x_dataStack !== undefined");

    // The notice's own observer of the feed column, marked as it is let go: a ResizeObserver Alpine keeps as it is.
    expect($page->script(<<<'JS'
        (() => {
            const observer = Alpine.$data(document.querySelector('[data-testid="cookie-notice"]')).observer

            window.rgNoticeLetGo = false
            observer.disconnect = function () {
                window.rgNoticeLetGo = true

                return ResizeObserver.prototype.disconnect.call(this)
            }

            return observer instanceof ResizeObserver
        })()
    JS))->toBeTrue();

    // A move the page's own script makes, as a wire:navigate link does: the body swapped, the window kept.
    $page->script("window.Livewire.navigate('".route('pages.cookies', absolute: false)."')");
    waitForScript($page, "location.pathname === '/cookies' && {$notice} === null");

    expect($page->script('window.rgNoticeLetGo'))->toBeTrue();

    $page->assertNoJavaScriptErrors();
});
