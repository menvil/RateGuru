<?php

use App\Models\Post;
use App\Models\PostSave;
use App\Models\ProjectSettings;
use App\Models\User;
use Tests\Browser\Support\ImageFixtures;
use Tests\Browser\Support\MobileViewports;

use function Pest\Laravel\actingAs;

afterEach(function () {
    ImageFixtures::cleanup();
});

// waitForImageLoaded()/imageFitGeometry() live in tests/Pest.php — shared
// with ResponsiveMediaBrowserTest, which requires them to be in Pest's
// always-loaded bootstrap rather than a bare function in this file (Pest's
// --parallel runner assigns whole files to separate worker processes, so a
// bare function here wouldn't be visible to that other file's worker).

/**
 * A picture's box — what holds the picture, or the img itself where nothing
 * does — then the same box with the picture taken away — its sources gone,
 * its src one that never loads — as [width, height]: a box drawn from the
 * picture's known size stays where it was, one sized by the picture
 * collapses.
 */
function pictureBoxWithAndWithoutItsPicture(mixed $page, string $selector): array
{
    $box = "document.querySelector('{$selector}')";
    $img = "({$box}.matches('img') ? {$box} : {$box}.querySelector('img'))";

    waitForImageLoaded($page, "{$selector}:is(img), {$selector} img");
    $loaded = $page->script("[{$box}.getBoundingClientRect().width, {$box}.getBoundingClientRect().height]");

    $page->script("(() => { const img = {$img}; img.closest('picture')?.querySelectorAll('source').forEach((source) => source.remove()); img.removeAttribute('srcset'); img.src = '/never-loads-' + Math.random() + '.jpg'; })()");
    waitForScript($page, "{$img}.complete && {$img}.naturalWidth === 0");

    return [$loaded, $page->script("[{$box}.getBoundingClientRect().width, {$box}.getBoundingClientRect().height]")];
}

/**
 * Opens the post's viewer from the post page, as its button would. Pressed
 * from the page itself: a box that collapsed leaves a pointer nothing to
 * press, and the test is to fail on the box's size rather than wait for it.
 */
function openPostViewer(mixed $page): void
{
    $page->script("document.querySelector('[data-testid=\"post-show-image-open\"]').click()");
    waitForPostViewer($page);
}

/** Waits until the post's viewer is done opening: faded in, which is after it has measured the room below the header. */
function waitForPostViewer(mixed $page): void
{
    waitForScript($page, <<<'JS'
        (() => {
            const viewer = document.querySelector('[data-testid="post-fullscreen-image"]')?.closest('[role="dialog"]')
            const style = viewer ? getComputedStyle(viewer) : null

            return style !== null && style.display !== 'none' && style.opacity === '1'
        })()
    JS);
}

/** A video's box as [width, height], and whether anything of the file has arrived. */
function videoBoxBeforeItsFile(mixed $page, string $selector): array
{
    $video = "document.querySelector('{$selector}')";

    // Nothing to size it by: no file fetched (preload="none", or not set until played), and its poster taken away.
    $page->script("{$video}.removeAttribute('poster')");

    return $page->script("[{$video}.getBoundingClientRect().width, {$video}.getBoundingClientRect().height, {$video}.readyState]");
}

it('draws a picture\'s box before the picture arrives, so nothing below it moves when it does', function (int $width, array $size) {
    $post = Post::factory()->published()->create(['title' => 'Boxed Picture', 'image_asset_id' => ImageFixtures::writeWithVariants(...$size)->id]);

    $page = visit(route('feed'))->resize($width, 900)->assertSee('Boxed Picture');
    [$loaded, $unloaded] = pictureBoxWithAndWithoutItsPicture($page, "[data-post-id=\"{$post->id}\"] [data-testid=\"post-card-image-open\"]");

    expect($unloaded[0])->toEqualWithDelta($loaded[0], 1.0)
        ->and($unloaded[1])->toEqualWithDelta($loaded[1], 1.0)
        ->and($loaded[0] / $loaded[1])->toEqualWithDelta($size[0] / $size[1], 0.02);
})->with([
    'a phone' => 390,
    'a desktop' => 1440,
])->with([
    'landscape' => [ImageFixtures::LANDSCAPE_16X9],
    'portrait' => [ImageFixtures::PORTRAIT_9X16],
    'panorama' => [ImageFixtures::PANORAMA],
]);

it('draws a feed video\'s box before anything of it arrives, its poster neither', function () {
    $post = Post::factory()->published()->create(['title' => 'Boxed Clip', 'image_asset_id' => ImageFixtures::writeVideo()->id]);

    $page = visit(route('feed'))->resize(390, 900)->assertSee('Boxed Clip');
    $box = videoBoxBeforeItsFile($page, "[data-post-id=\"{$post->id}\"] [data-testid=\"post-video\"] video");

    // The fixture's file is 160 × 90: its own size, never stretched past it — not the browser's 300 × 150.
    expect($box[0])->toEqualWithDelta(160, 1.0)
        ->and($box[1])->toEqualWithDelta(90, 1.0)
        ->and($box[2])->toBe(0);
});

it('draws the post page\'s picture box, and its viewer\'s, before the picture arrives', function (int $width, array $size) {
    $post = Post::factory()->published()->create(['title' => 'Boxed Hero', 'image_asset_id' => ImageFixtures::writeWithVariants(...$size)->id]);

    $page = visit(route('posts.show', $post))->resize($width, 900)->assertSee('Boxed Hero');
    [$loaded, $unloaded] = pictureBoxWithAndWithoutItsPicture($page, '[data-testid="post-show-image-open"]');

    expect($unloaded[0])->toEqualWithDelta($loaded[0], 1.0)
        ->and($unloaded[1])->toEqualWithDelta($loaded[1], 1.0)
        ->and($loaded[0] / $loaded[1])->toEqualWithDelta($size[0] / $size[1], 0.02);

    openPostViewer($page);
    [$loaded, $unloaded] = pictureBoxWithAndWithoutItsPicture($page, '[data-testid="post-fullscreen-image"]');

    expect($unloaded[0])->toEqualWithDelta($loaded[0], 1.0)
        ->and($unloaded[1])->toEqualWithDelta($loaded[1], 1.0)
        ->and($loaded[0] / $loaded[1])->toEqualWithDelta($size[0] / $size[1], 0.02);
})->with([
    'a phone' => 390,
    'a desktop' => 1440,
])->with([
    'landscape' => [ImageFixtures::LANDSCAPE_16X9],
    'portrait' => [ImageFixtures::PORTRAIT_9X16],
]);

it('draws the post page\'s video box, and its viewer\'s, before anything of it arrives', function () {
    $post = Post::factory()->published()->create(['title' => 'Boxed Hero Clip', 'image_asset_id' => ImageFixtures::writeVideo()->id]);

    $page = visit(route('posts.show', $post))->resize(390, 900)->assertSee('Boxed Hero Clip');
    $hero = videoBoxBeforeItsFile($page, '[data-testid="post-show-hero"] [data-testid="post-video"] video');

    // The viewer's poster is set as it comes into sight: taken away once it has been.
    openPostViewer($page);
    waitForScript($page, "document.querySelector('[data-testid=\"post-fullscreen-image\"]').hasAttribute('poster')");
    $viewer = videoBoxBeforeItsFile($page, '[data-testid="post-fullscreen-image"]');

    // The fixture's file is 160 × 90, and nothing of it fetched: drawn at that size, not the browser's 300 × 150.
    foreach ([$hero, $viewer] as $box) {
        expect($box[0])->toEqualWithDelta(160, 1.0)
            ->and($box[1])->toEqualWithDelta(90, 1.0)
            ->and($box[2])->toBe(0);
    }
});

it('does not crop a portrait image in the desktop feed and keeps it narrower than the card', function () {
    $post = Post::factory()->published()->create([
        'title' => 'Portrait Feed Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PORTRAIT_9X16)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(1440, 1000)
        ->assertSee('Portrait Feed Post');

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');
    $cardWidth = $page->script('document.querySelector(\'[data-testid="post-card"]\').getBoundingClientRect().width');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($geometry['width'])->toBeLessThan($cardWidth * 0.9);
});

it('lets a landscape image use the available card width in the desktop feed', function () {
    $post = Post::factory()->published()->create([
        'title' => 'Landscape Feed Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::LANDSCAPE_16X9)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(1440, 1000)
        ->assertSee('Landscape Feed Post');

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');
    $cardWidth = $page->script('document.querySelector(\'[data-testid="post-card"]\').getBoundingClientRect().width');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($geometry['width'])->toBeGreaterThan($cardWidth * 0.9);
});

it('does not crop a panorama image in the desktop feed', function () {
    $post = Post::factory()->published()->create([
        'title' => 'Panorama Feed Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PANORAMA)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(1440, 1000)
        ->assertSee('Panorama Feed Post');

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05);
});

it('does not horizontally overflow the mobile feed with a portrait image', function () {
    Post::factory()->published()->create([
        'title' => 'Mobile Portrait Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PORTRAIT_9X16)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(...MobileViewports::MOBILE)
        ->assertSee('Mobile Portrait Post');

    waitForViewportSize($page, ...MobileViewports::MOBILE);

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');
    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($overflow)->toBeLessThanOrEqual(1);
});

it('does not horizontally overflow the tablet feed with a panorama image', function () {
    Post::factory()->published()->create([
        'title' => 'Tablet Panorama Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PANORAMA)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(...MobileViewports::TABLET)
        ->assertSee('Tablet Panorama Post');

    waitForViewportSize($page, ...MobileViewports::TABLET);

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');
    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($overflow)->toBeLessThanOrEqual(1);
});

it('shows the full image in the desktop split-view drawer without cropping or page overflow', function () {
    Post::factory()->published()->create([
        'title' => 'Drawer Portrait Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PORTRAIT_3X4)->id,
    ]);

    $page = visit(route('feed'))
        ->resize(1440, 1000)
        // Click the title rather than the card root: a tall portrait image can
        // dominate the card's bounding box, and clicking the card's center
        // would land on the image's own click-to-zoom button instead of
        // bubbling up to the card's select-post handler.
        ->click('[data-testid="post-card-title"]')
        ->waitForText('Drawer Portrait Post')
        ->assertVisible('[data-testid="post-detail-column"] [data-testid="post-drawer"]');

    // Waits for the drawer's image, which only the opened drawer has.
    $geometry = imageFitGeometry($page, '[data-testid="post-detail-column"] [data-testid="post-drawer-image-open"] img');
    waitForViewportSize($page, 1440, 1000);
    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($overflow)->toBeLessThanOrEqual(1);
});

it('does not crop the standalone post image and does not overflow the viewport', function () {
    $post = Post::factory()->published()->create([
        'title' => 'Standalone Portrait Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PORTRAIT_9X16)->id,
    ]);

    $page = visit(route('posts.show', $post))
        ->resize(1440, 1000)
        ->assertSee('Standalone Portrait Post');

    waitForViewportSize($page, 1440, 1000);

    $geometry = imageFitGeometry($page, '[data-testid="post-show-image-open"] img');
    $overflow = $page->script('document.documentElement.scrollWidth - window.innerWidth');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($overflow)->toBeLessThanOrEqual(1);
});

it('preserves contain behavior for the fullscreen image and does not stretch it', function () {
    $post = Post::factory()->published()->create([
        'title' => 'Fullscreen Panorama Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PANORAMA)->id,
    ]);

    $page = visit(route('posts.show', $post))
        ->resize(1440, 1000)
        ->click('[data-testid="post-show-image-open"]');

    waitForPostViewer($page);

    $geometry = imageFitGeometry($page, '[data-testid="post-fullscreen-image"]');
    $viewportHeight = $page->script('window.innerHeight');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05)
        ->and($geometry['height'])->toBeLessThanOrEqual($viewportHeight * 0.82);
});

it('does not crop post images in the profile feed', function () {
    $author = User::factory()->create(['username' => 'media_profile_author']);
    Post::factory()->published()->for($author)->create([
        'title' => 'Profile Feed Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::LANDSCAPE_3X2)->id,
    ]);

    $page = visit(route('profile.show', 'media_profile_author'))
        ->resize(1440, 1000)
        ->assertSee('Profile Feed Post');

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05);
});

it('does not crop post images on the saved posts page', function () {
    ProjectSettings::factory()->create(['feature_flags' => ['show_saved_posts' => true]]);
    $user = User::factory()->create();
    $post = Post::factory()->published()->create([
        'title' => 'Saved Portrait Post',
        'image_asset_id' => ImageFixtures::write(...ImageFixtures::PORTRAIT_3X4)->id,
    ]);
    PostSave::factory()->create(['user_id' => $user->id, 'post_id' => $post->id]);

    actingAs($user);

    $page = visit(route('saved-posts.index'))
        ->resize(1440, 1000)
        ->assertSee('Saved Portrait Post');

    $geometry = imageFitGeometry($page, '[data-testid="post-card-image-open"] img');

    expect($geometry['ratioDiff'])->toBeLessThan(0.05);
});
