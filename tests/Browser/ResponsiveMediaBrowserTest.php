<?php

use App\Enums\MediaKind;
use App\Models\Post;
use App\Models\User;
use Tests\Browser\Support\ImageFixtures;

beforeEach(function () {
    // Measured as pages draw them: in a <picture> with the AVIF copies first
    // wherever this PHP's GD writes AVIF, as the <img> alone where it cannot.
    withAvifCopiesWhereGdCan();
});

afterEach(function () {
    ImageFixtures::cleanup();
});

it('serves the AVIF copy to a browser that reads AVIF, from a picture that adds no box of its own', function () {
    withGdAvifEncoder();
    // Textured like a photo, so its AVIF copies come out well under their
    // WebP whatever the codecs' build: a flat picture's margin is thin.
    $post = Post::factory()->published()->create([
        'title' => 'AVIF Feed Post',
        'image_asset_id' => ImageFixtures::writeWithVariants(...ImageFixtures::LANDSCAPE_16X9, textured: true)->id,
    ]);

    $page = resizeAndSettle(visit(route('feed')), 1440, 900)->assertSee('AVIF Feed Post');
    $selector = '[data-testid="post-card-image-open"] img';
    waitForImageLoaded($page, $selector);

    $drawn = $page->script(<<<JS
        (() => {
            const img = document.querySelector('{$selector}');
            const picture = img.parentElement;
            return {
                parent: picture.tagName,
                display: getComputedStyle(picture).display,
                source: picture.querySelector('source')?.type,
                current: img.currentSrc,
                fallback: img.getAttribute('src'),
            };
        })()
    JS);

    expect($drawn['parent'])->toBe('PICTURE')
        ->and($drawn['display'])->toBe('contents')
        ->and($drawn['source'])->toBe('image/avif')
        ->and($drawn['current'])->toEndWith('.avif')
        ->and($drawn['fallback'])->toEndWith('.webp');

    // Drawn as the img alone was: filling the box its slot was measured for.
    $feed = drawnAgainstItsSlot($page, $selector);
    expect(abs($feed['drawn'] - $feed['box']))->toBeLessThan(2)
        ->and($feed['slot'])->toBeGreaterThanOrEqual((int) floor($feed['drawn']) - 1);

    $page = resizeAndSettle(visit(route('posts.show', $post)), 1440, 900);
    $show = drawnAgainstItsSlot($page, '[data-testid="post-show-hero"] img');
    expect($page->script('document.querySelector(\'[data-testid="post-show-hero"] img\').currentSrc'))->toEndWith('.avif')
        ->and(abs($show['drawn'] - $show['box']))->toBeLessThan(2);
});

it('draws an avatar\'s AVIF copy filling its circle, as its img did', function () {
    withGdAvifEncoder();
    $author = User::factory()->create([
        'avatar_asset_id' => ImageFixtures::writeWithVariants(400, 400, MediaKind::Avatar, textured: true)->id,
    ]);
    $post = Post::factory()->published()->for($author)->create(['title' => 'AVIF Avatar Post']);

    $page = resizeAndSettle(visit(route('posts.show', $post)), 1440, 900)->assertSee('AVIF Avatar Post');
    $selector = 'img[srcset*="avatar_128"]';
    waitForImageLoaded($page, $selector);

    $drawn = $page->script(<<<JS
        (() => {
            const img = document.querySelector('{$selector}');
            const circle = img.closest('picture').parentElement.getBoundingClientRect();
            const shown = img.getBoundingClientRect();
            return {
                parent: img.parentElement.tagName,
                current: img.currentSrc,
                offset: Math.max(Math.abs(shown.left - circle.left), Math.abs(shown.top - circle.top), Math.abs(shown.width - circle.width), Math.abs(shown.height - circle.height)),
                size: Math.round(circle.width),
            };
        })()
    JS);

    expect($drawn['parent'])->toBe('PICTURE')
        ->and($drawn['current'])->toEndWith('.avif')
        // size-9 for the author on a post's page; the img covers it exactly.
        ->and($drawn['size'])->toBe(36)
        ->and($drawn['offset'])->toBeLessThan(0.5);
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
 * The picture's drawn width against the slot `sizes` gave it, and against the
 * width its box leaves it. A srcset picture's natural width is that slot: its
 * file's pixels over the density the slot implies. Drawn at its natural
 * width, a picture with too small a slot would match it, so the box is
 * measured on its own: the content width of the nearest block around the
 * picture that is not sized to it, narrowed by the height cap at the
 * picture's shape.
 *
 * @return array{drawn: float, slot: int, box: float}
 */
function drawnAgainstItsSlot(mixed $page, string $selector): array
{
    $visible = "[...document.querySelectorAll('{$selector}')].find((img) => img.offsetParent !== null)";
    $page->script("{$visible}?.scrollIntoView({block: 'center'})");

    waitForScript($page, "(() => { const img = {$visible}; return !! (img && img.complete && img.naturalWidth > 0); })()", true, 5.0);

    return $page->script(<<<JS
        (() => {
            const img = {$visible};
            let block = img.parentElement;
            // Past the button and any wrapper sized to the picture itself:
            // an inline box, or an item of a flex or grid box.
            const fitsItsContent = (element) => {
                const display = getComputedStyle(element).display;
                const around = element.parentElement ? getComputedStyle(element.parentElement).display : '';

                return display === 'contents' || display.startsWith('inline') || /(^|-)(flex|grid)$/.test(around);
            };
            while (block && fitsItsContent(block)) {
                block = block.parentElement;
            }
            const style = getComputedStyle(block);
            let box = block.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            const cap = parseFloat(getComputedStyle(img).maxHeight);
            if (Number.isFinite(cap)) {
                box = Math.min(box, cap * img.naturalWidth / img.naturalHeight);
            }
            return { drawn: img.getBoundingClientRect().width, slot: img.naturalWidth, box };
        })()
    JS);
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
            ->and($image['slot'] - $image['drawn'])->toBeLessThan($slack, $where)
            // And it fills its box: a slot narrower than the box would draw it small.
            ->and(abs($image['drawn'] - $image['box']))->toBeLessThan(2, $where);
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
        ->and(abs($feed['drawn'] - $feed['box']))->toBeLessThan(2)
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
            ->and($image['slot'] - $image['drawn'])->toBeLessThan(24, $where)
            ->and(abs($image['drawn'] - $image['box']))->toBeLessThan(2, $where);
    }
})->with([
    'phone' => [390, 844],
    'tablet' => [768, 1024],
    'desktop' => [1440, 900],
]);
