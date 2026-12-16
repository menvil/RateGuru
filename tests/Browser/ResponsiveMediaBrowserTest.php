<?php

use App\Models\Post;
use App\Models\User;
use Tests\Browser\Support\ImageFixtures;

afterEach(function () {
    ImageFixtures::cleanup();
});

it('renders a positive intrinsic width/height and a real srcset once variants exist', function () {
    Post::factory()->published()->create([
        'title' => 'Responsive Feed Post',
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(1440, 1000)
        ->assertSee('Responsive Feed Post');

    $selector = '[data-testid="post-card-image-open"] img';
    waitForImageLoaded($page, $selector);

    $attributes = $page->script(<<<JS
        (() => {
            const img = document.querySelector('{$selector}');
            return {
                width: img.getAttribute('width'),
                height: img.getAttribute('height'),
                srcset: img.getAttribute('srcset'),
                sizes: img.getAttribute('sizes'),
            };
        })()
    JS);

    expect((int) $attributes['width'])->toBeGreaterThan(0)
        ->and((int) $attributes['height'])->toBeGreaterThan(0)
        ->and($attributes['srcset'])->not->toBeEmpty()
        ->and($attributes['srcset'])->toContain('w,')
        ->and($attributes['sizes'])->not->toBeEmpty();

    $geometry = imageFitGeometry($page, $selector);
    expect($geometry['ratioDiff'])->toBeLessThan(0.05);
});

it('draws a photo smaller than its place at its own size, never stretched past its pixels, in the feed and on its page', function (int $width) {
    $post = Post::factory()->published()->create([
        'title' => 'Small Photo Post',
        'image_asset_id' => ImageFixtures::writeWithVariants(443, 460)->id,
    ]);
    $drawn = fn (mixed $page, string $selector): array => $page->script(<<<JS
        (() => {
            const img = document.querySelector('{$selector}');
            const shown = img.getBoundingClientRect();
            return { width: Math.round(shown.width), height: Math.round(shown.height), sizes: img.getAttribute('sizes') };
        })()
    JS);

    $page = visit(route('feed'))->resize($width, 1000)->assertSee('Small Photo Post');
    $selector = '[data-testid="post-card-image-open"] img';
    waitForImageLoaded($page, $selector);
    $feed = $drawn($page, $selector);

    $page = visit(route('posts.show', $post))->resize($width, 1000);
    $selector = '[data-testid="post-show-hero"] img';
    waitForImageLoaded($page, $selector);
    $show = $drawn($page, $selector);

    foreach ([$feed, $show] as $image) {
        expect($image['width'])->toBeLessThanOrEqual(443)->toBeGreaterThan(0)
            ->and($image['height'])->toBeLessThanOrEqual(460)
            ->and($image['sizes'])->toContain('443px');
    }

    // Wide enough for its own size, it has it.
    if ($width === 1440) {
        expect($feed['width'])->toBe(443)->and($show['width'])->toBe(443);
    }
})->with([1440, 390]);

/**
 * The picture's drawn width against the slot `sizes` gave it. A srcset
 * picture's natural width is that slot: its file's pixels over the density
 * the slot implies.
 *
 * @return array{drawn: float, slot: int}
 */
function drawnAgainstItsSlot(mixed $page, string $selector): array
{
    $visible = "[...document.querySelectorAll('{$selector}')].find((img) => img.offsetParent !== null)";
    $page->script("{$visible}?.scrollIntoView({block: 'center'})");
    $deadline = microtime(true) + 5.0;

    do {
        $measured = $page->script(<<<JS
            (() => {
                const img = {$visible};
                return img && img.complete && img.naturalWidth > 0
                    ? { drawn: img.getBoundingClientRect().width, slot: img.naturalWidth }
                    : null;
            })()
        JS);

        if ($measured === null) {
            browserTestPause(0.05);
        }
    } while ($measured === null && microtime(true) < $deadline);

    expect($measured)->not->toBeNull();

    return $measured;
}

it('asks for a file as wide as the picture is drawn, never narrower, in the feed, the drawer and on its page', function (int $width, int $height) {
    $post = Post::factory()->published()->create([
        'title' => 'Slot Fit Post',
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);

    // Settled: a picture's natural width follows a resize a frame late.
    $page = resizeAndSettle(visit(route('feed')), $width, $height)->assertSee('Slot Fit Post');
    $feed = drawnAgainstItsSlot($page, '[data-testid="post-card-image-open"] img');

    $page->click('[data-testid="post-card-title"]')->waitForText('Slot Fit Post');
    $drawer = drawnAgainstItsSlot($page, '[data-testid="post-drawer-image-open"] img');

    $page = resizeAndSettle(visit(route('posts.show', $post)), $width, $height);
    $show = drawnAgainstItsSlot($page, '[data-testid="post-show-hero"] img');

    // Under the drawn width the picture would shrink — it is drawn at the
    // width its slot gives it — and over it the browser fetches pixels it
    // never shows; a scrollbar's width of slack is all a slot may have, and
    // the card's, which stops at a profile's wider column, 76px more on the
    // feed. The natural width is rounded down from the file's pixels over its
    // density, so it may read a pixel short.
    foreach (['feed' => [$feed, 24 + 76], 'drawer' => [$drawer, 24], 'page' => [$show, 24]] as $where => [$image, $slack]) {
        expect($image['slot'])->toBeGreaterThanOrEqual((int) floor($image['drawn']) - 1, $where)
            ->and($image['slot'] - $image['drawn'])->toBeLessThan($slack, $where);
    }
})->with([
    'phone' => [390, 844],
    'tablet' => [768, 1024],
    'desktop' => [1440, 900],
]);

it('narrows a portrait photo\'s slot to the width its height cap leaves it in the feed', function () {
    Post::factory()->published()->create([
        'title' => 'Tall Slot Post',
        'image_asset_id' => ImageFixtures::writeWithVariants(900, 1200)->id,
    ]);

    $page = resizeAndSettle(visit(route('feed')), 1440, 900)->assertSee('Tall Slot Post');
    $feed = drawnAgainstItsSlot($page, '[data-testid="post-card-image-open"] img');

    // 75vh of a 900px window is 675px tall, so a 3:4 photo is drawn about
    // 506px wide, where the column alone would have asked for 742.
    expect($feed['drawn'])->toBeLessThan(520)
        ->and($feed['slot'])->toBeGreaterThanOrEqual((int) floor($feed['drawn']) - 1)
        ->and($feed['slot'] - $feed['drawn'])->toBeLessThan(24);
});

it('asks for a file as wide as the picture is drawn on a profile, in its card and in the panel opened over it', function (int $width, int $height) {
    $author = User::factory()->create();
    Post::factory()->published()->for($author)->create([
        'title' => 'Profile Slot Post',
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);

    // A profile's column is wider than the feed's, and its panel opens over
    // the page, wider than the one beside the feed.
    $page = resizeAndSettle(visit(route('profile.show', $author->public_username)), $width, $height)->assertSee('Profile Slot Post');
    $card = drawnAgainstItsSlot($page, '[data-testid="post-card-image-open"] img');

    $page->click('[data-testid="post-card-title"]')->waitForText('Profile Slot Post');
    $overlay = drawnAgainstItsSlot($page, '[data-testid="post-drawer-image-open"] img');

    foreach (['card' => $card, 'overlay' => $overlay] as $where => $image) {
        expect($image['slot'])->toBeGreaterThanOrEqual((int) floor($image['drawn']) - 1, $where)
            ->and($image['slot'] - $image['drawn'])->toBeLessThan(24, $where);
    }
})->with([
    'phone' => [390, 844],
    'tablet' => [768, 1024],
    'desktop' => [1440, 900],
]);
