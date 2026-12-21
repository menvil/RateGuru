<?php

use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\PostImageContext;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Support\Media\PostImagePresenter;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
});

it('returns null when the post has no image asset', function () {
    $post = Post::factory()->published()->create(['image_asset_id' => null])->load('imageAsset.variants');

    expect(app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed))->toBeNull();
});

it('returns null for a private image asset even when its variants are already loaded, instead of throwing', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'visibility' => MediaVisibility::Private,
    ]);
    MediaVariant::factory()->named(MediaVariantName::PostFeed640)->create([
        'media_asset_id' => $asset->id,
        'width' => 640,
        'height' => 427,
    ]);
    $post = Post::factory()->published()->create(['image_asset_id' => $asset->id])
        ->load('imageAsset.variants');

    expect($post->imageAsset->relationLoaded('variants'))->toBeTrue();
    expect(app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed))->toBeNull();
});

it('falls back to the master image when no variants exist yet', function () {
    $post = postWithVariants([]);

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed);

    expect($image)->not->toBeNull()
        ->and($image->srcset)->toBeNull()
        ->and($image->sizes)->toBeNull()
        ->and($image->width)->toBe($post->imageAsset->width)
        ->and($image->height)->toBe($post->imageAsset->height);
});

it('offers the 960 between the 640 and the 1280 in the feed, the drawer and on the post\'s page', function (PostImageContext $context, array $widths) {
    $post = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed960->value => [960, 640],
        MediaVariantName::PostFeed1280->value => [1280, 853],
        MediaVariantName::PostDetail1920->value => [1920, 1280],
    ]);

    $image = app(PostImagePresenter::class)->responsive($post, $context);

    expect($image->srcset)->toBe(implode(', ', array_map(
        fn (int $width): string => variantUrl($post, MediaVariantName::from([640 => 'post_feed_640', 960 => 'post_feed_960', 1280 => 'post_feed_1280', 1920 => 'post_detail_1920'][$width]))." {$width}w",
        $widths,
    )));
})->with([
    'feed' => [PostImageContext::Feed, [640, 960, 1280]],
    'drawer' => [PostImageContext::Drawer, [640, 960, 1280]],
    'overlay' => [PostImageContext::Overlay, [640, 960, 1280]],
    'standalone' => [PostImageContext::Standalone, [640, 960, 1280, 1920]],
]);

it('takes the 960 for the feed\'s src when the 640 is missing, before the 1280', function () {
    $post = postWithVariants([
        MediaVariantName::PostFeed960->value => [960, 640],
        MediaVariantName::PostFeed1280->value => [1280, 853],
    ]);

    expect(app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed))
        ->src->toBe(variantUrl($post, MediaVariantName::PostFeed960))
        ->width->toBe(960);
});

it('offers the AVIF copies of the srcset\'s files beside it, at the same widths', function (PostImageContext $context, array $names) {
    $variants = [];

    foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920] as $name) {
        $width = ['post_feed_640' => 640, 'post_feed_960' => 960, 'post_feed_1280' => 1280, 'post_detail_1920' => 1920][$name->value];
        $variants[$name->value] = [$width, (int) round($width * 2 / 3)];
        $variants[$name->avif()->value] = $variants[$name->value];
    }

    $post = postWithVariants($variants);

    $image = app(PostImagePresenter::class)->responsive($post, $context);

    expect($image->avifSrcset)->toBe(implode(', ', array_map(
        fn (MediaVariantName $name): string => variantUrl($post, $name->avif()).' '.$variants[$name->value][0].'w',
        $names,
    )))
        ->and($image->avifSrcset)->toContain('.avif')
        // The <img> keeps its WebP.
        ->and($image->srcset)->not->toContain('.avif')
        ->and($image->src)->not->toContain('.avif');
})->with([
    'feed' => [PostImageContext::Feed, [MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280]],
    'drawer' => [PostImageContext::Drawer, [MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280]],
    'standalone' => [PostImageContext::Standalone, [MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920]],
]);

it('offers no AVIF source unless every file of the srcset has its copy', function () {
    // An asset made before the 960 and the copies, then one with a copy not kept.
    $earlier = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed1280->value => [1280, 853],
    ]);
    $partly = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed960->value => [960, 640],
        MediaVariantName::PostFeed1280->value => [1280, 853],
        MediaVariantName::PostFeed960Avif->value => [960, 640],
        MediaVariantName::PostFeed1280Avif->value => [1280, 853],
    ]);
    $presenter = app(PostImagePresenter::class);

    expect($presenter->responsive($earlier, PostImageContext::Feed))
        ->srcset->toBe(variantUrl($earlier, MediaVariantName::PostFeed640).' 640w, '.variantUrl($earlier, MediaVariantName::PostFeed1280).' 1280w')
        ->avifSrcset->toBeNull()
        ->and($presenter->responsive($partly, PostImageContext::Feed))
        ->srcset->toContain('960w')
        ->avifSrcset->toBeNull();
});

it('offers no AVIF source in the viewer, whose srcset may end in the master', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2000, 1333)->create();
    MediaVariant::factory()->named(MediaVariantName::PostDetail1920)->create(['media_asset_id' => $asset->id, 'width' => 1920, 'height' => 1280]);
    MediaVariant::factory()->named(MediaVariantName::PostDetail1920Avif)->create(['media_asset_id' => $asset->id, 'width' => 1920, 'height' => 1280]);
    $post = Post::factory()->published()->create(['image_asset_id' => $asset->id])->load('imageAsset.variants');

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Fullscreen);

    expect($image->srcset)->toContain('2000w')
        ->and($image->avifSrcset)->toBeNull();
});

it('offers one AVIF copy for a small upload whose variants are all one width', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(443, 460)->create();

    foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280, MediaVariantName::PostFeed640Avif] as $name) {
        MediaVariant::factory()->named($name)->create(['media_asset_id' => $asset->id, 'width' => 443, 'height' => 460]);
    }

    $post = Post::factory()->published()->create(['image_asset_id' => $asset->id])->load('imageAsset.variants');

    // The 640 stands for the three, so its copy is the AVIF source whole.
    expect(app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed))
        ->srcset->toBe(variantUrl($post, MediaVariantName::PostFeed640).' 443w')
        ->avifSrcset->toBe(variantUrl($post, MediaVariantName::PostFeed640Avif).' 443w');
});

it('prefers feed_640 as src and includes only feed_640/feed_1280 in the feed srcset', function () {
    $post = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed1280->value => [1280, 853],
        MediaVariantName::PostDetail1920->value => [1920, 1280],
    ]);

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed);

    expect($image->width)->toBe(640)
        ->and($image->height)->toBe(427)
        ->and($image->srcset)->toContain('640w')
        ->and($image->srcset)->toContain('1280w')
        ->and($image->srcset)->not->toContain('1920w')
        ->and($image->sizes)->not->toBeNull();
});

it('falls back through the chain to a detail variant for feed when smaller ones are missing', function () {
    $post = postWithVariants([
        MediaVariantName::PostDetail1920->value => [1920, 1280],
    ]);

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed);

    // 1920 isn't in feed's srcset membership, but it's still preferred over
    // falling all the way back to the master for `src`.
    expect($image->width)->toBe(1920)
        ->and($image->srcset)->toBeNull()
        ->and($image->sizes)->toBeNull();
});

it('prefers feed_1280 for standalone and offers feed_640, feed_1280 and detail_1920 in its srcset', function () {
    $post = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed1280->value => [1280, 853],
        MediaVariantName::PostDetail1920->value => [1920, 1280],
    ]);

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Standalone);

    // The 640 is there for a phone at 2x, which draws the post's page about
    // 632 device pixels wide.
    expect($image->width)->toBe(1280)
        ->and($image->srcset)->toBe(variantUrl($post, MediaVariantName::PostFeed640).' 640w, '.variantUrl($post, MediaVariantName::PostFeed1280).' 1280w, '.variantUrl($post, MediaVariantName::PostDetail1920).' 1920w');
});

it('prefers detail_1920 for fullscreen and includes the master when it is not drastically larger', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2000, 1333)->create();
    MediaVariant::factory()->named(MediaVariantName::PostDetail1920)->create([
        'media_asset_id' => $asset->id,
        'width' => 1920,
        'height' => 1280,
    ]);
    $post = Post::factory()->published()->create(['image_asset_id' => $asset->id])->load('imageAsset.variants');

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Fullscreen);

    expect($image->width)->toBe(1920)
        ->and($image->srcset)->toContain('1920w')
        ->and($image->srcset)->toContain('2000w');
});

it('excludes the master from the fullscreen srcset when it is drastically larger than detail_1920', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(6000, 4000)->create();
    MediaVariant::factory()->named(MediaVariantName::PostDetail1920)->create([
        'media_asset_id' => $asset->id,
        'width' => 1920,
        'height' => 1280,
    ]);
    $post = Post::factory()->published()->create(['image_asset_id' => $asset->id])->load('imageAsset.variants');

    $image = app(PostImagePresenter::class)->responsive($post, PostImageContext::Fullscreen);

    expect($image->srcset)->toContain('1920w')
        ->and($image->srcset)->not->toContain('6000w');
});

it('never offers a slot wider than the widest file, so a photo smaller than its place is drawn at its own size, not stretched', function (PostImageContext $context, string $sizes) {
    // A 443 × 460 upload: every display variant is the photo's own size, never upscaled.
    $asset = MediaAsset::factory()->postImage()->dimensions(443, 460)->create();

    foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920] as $name) {
        MediaVariant::factory()->named($name)->create(['media_asset_id' => $asset->id, 'width' => 443, 'height' => 460]);
    }

    $post = Post::factory()->published()->create(['image_asset_id' => $asset->id])->load('imageAsset.variants');

    $image = app(PostImagePresenter::class)->responsive($post, $context);

    // Its variants are all 443 wide: one candidate, never the same width twice.
    expect($image->sizes)->toBe($sizes)
        ->and(substr_count((string) $image->srcset, '443w'))->toBe(1);
})->with([
    // 72.23vh: a 75vh cap lets a 443 × 460 photo be 75 × 443 / 460 vh wide.
    'feed' => [PostImageContext::Feed, '(min-width: 64rem) min(calc(100vw - 366px), calc(53.25rem - 34px), 443px, 72.23vh), (min-width: 40rem) min(calc(100vw - 126px), calc(53.25rem - 34px), 443px, 72.23vh), min(calc(100vw - 94px), 443px, 72.23vh)'],
    'drawer' => [PostImageContext::Drawer, '(min-width: 64rem) min(calc(60vw - 254px), 610px, 443px, 67.41vh), (min-width: 40rem) min(calc(100vw - 67px), 443px, 67.41vh), min(calc(100vw - 43px), 443px, 67.41vh)'],
    'overlay' => [PostImageContext::Overlay, '(min-width: 64rem) min(calc(70vw - 91px), 917px, 443px, 67.41vh), (min-width: 40rem) min(calc(100vw - 67px), 443px, 67.41vh), min(calc(100vw - 43px), 443px, 67.41vh)'],
    'standalone' => [PostImageContext::Standalone, '(min-width: 64rem) min(calc(100vw - 346px), 778px, 443px, 72.23vh), (min-width: 40rem) min(calc(100vw - 90px), 778px, 443px, 72.23vh), min(calc(100vw - 74px), 443px, 72.23vh)'],
    // The master, as wide as the detail variant, is not offered a second time;
    // the viewer measures its own height, so there is no cap.
    'fullscreen' => [PostImageContext::Fullscreen, '(min-width: 40rem) min(96vw, 1200px, 443px), min(100vw, 443px)'],
]);

it('caps the slot at the widest file offered in the context, which leaves a photo wider than its place filling it as before', function () {
    $post = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed1280->value => [1280, 853],
        MediaVariantName::PostDetail1920->value => [1920, 1280],
    ]);
    $presenter = app(PostImagePresenter::class);

    // 3:2 landscape: a 75vh cap leaves it 112.5vh wide, which a screen this wide never reaches.
    expect($presenter->responsive($post, PostImageContext::Feed)->sizes)->toBe('(min-width: 64rem) min(calc(100vw - 366px), calc(53.25rem - 34px), 1280px, 112.5vh), (min-width: 40rem) min(calc(100vw - 126px), calc(53.25rem - 34px), 1280px, 112.5vh), min(calc(100vw - 94px), 1280px, 112.5vh)')
        ->and($presenter->responsive($post, PostImageContext::Standalone)->sizes)->toBe('(min-width: 64rem) min(calc(100vw - 346px), 778px, 1920px, 112.5vh), (min-width: 40rem) min(calc(100vw - 90px), 778px, 1920px, 112.5vh), min(calc(100vw - 74px), 1920px, 112.5vh)');

    // 700 wide: the feed's 1280 variant is the photo's own 700, so its slot is 700, not 820.
    $narrow = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 480],
        MediaVariantName::PostFeed1280->value => [700, 525],
    ]);

    expect($presenter->responsive($narrow, PostImageContext::Feed))
        ->srcset->toBe(variantUrl($narrow, MediaVariantName::PostFeed640).' 640w, '.variantUrl($narrow, MediaVariantName::PostFeed1280).' 700w')
        ->sizes->toBe('(min-width: 64rem) min(calc(100vw - 366px), calc(53.25rem - 34px), 700px, 112.5vh), (min-width: 40rem) min(calc(100vw - 126px), calc(53.25rem - 34px), 700px, 112.5vh), min(calc(100vw - 94px), 700px, 112.5vh)');
});

it('narrows a portrait photo\'s slot to the width its height cap leaves it, so a desktop feed picks the file it draws', function () {
    // 3:4 portrait: a 75vh feed draws it 56.25vh wide, about 506px on a 900px-tall
    // window, where the column would have asked for 742px and the 1280 file.
    $post = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 853],
        MediaVariantName::PostFeed1280->value => [1280, 1707],
    ]);
    $post->imageAsset->update(['width' => 3000, 'height' => 4000]);

    expect(app(PostImagePresenter::class)->responsive($post, PostImageContext::Feed)->sizes)
        ->toContain('(min-width: 64rem) min(calc(100vw - 366px), calc(53.25rem - 34px), 1280px, 56.25vh)');

    // Without the upload's own size, its variant's shape stands in for it.
    $post->imageAsset->update(['width' => null, 'height' => null]);

    expect(app(PostImagePresenter::class)->responsive($post->fresh('imageAsset.variants'), PostImageContext::Feed)->sizes)
        ->toContain('(min-width: 64rem) min(calc(100vw - 366px), calc(53.25rem - 34px), 1280px, 56.27vh)');
});
