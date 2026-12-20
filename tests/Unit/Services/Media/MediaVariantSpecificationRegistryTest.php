<?php

use App\Enums\MediaKind;
use App\Enums\MediaResizeMode;
use App\Enums\MediaVariantName;
use App\Services\Media\AvifEncoding;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;

/** @return list<string> */
function registeredNames(MediaKind $kind, bool $avif): array
{
    return array_map(
        fn (MediaVariantSpecification $spec): string => $spec->name->value,
        (new MediaVariantSpecificationRegistry(new AvifEncoding(available: $avif)))->for($kind),
    );
}

it('returns the four contain post-image variants followed by the open graph cover variant', function () {
    $specs = (new MediaVariantSpecificationRegistry(new AvifEncoding(available: false)))->for(MediaKind::PostImage);

    expect($specs)->toHaveCount(5);

    $names = array_map(fn (MediaVariantSpecification $spec): MediaVariantName => $spec->name, $specs);

    expect($names)->toBe([
        MediaVariantName::PostFeed640,
        MediaVariantName::PostFeed960,
        MediaVariantName::PostFeed1280,
        MediaVariantName::PostDetail1920,
        MediaVariantName::OpenGraph,
    ]);

    $containSpecs = array_slice($specs, 0, 4);

    foreach ($containSpecs as $spec) {
        expect($spec->mode)->toBe(MediaResizeMode::Contain)
            ->and($spec->maxWidth)->toBeGreaterThan(0)
            ->and($spec->maxHeight)->toBeGreaterThan(0)
            ->and($spec->quality)->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
            // Whatever the upload was: a PNG photo made a 1 MB feed variant.
            ->and($spec->outputMimeType)->toBe('image/webp')
            ->and($spec->alternativeOf)->toBeNull();
    }

    $widths = array_map(fn (MediaVariantSpecification $spec): int => $spec->maxWidth, $containSpecs);
    expect($widths)->toBe([640, 960, 1280, 1920]);
});

it('caps the 960 variant\'s height as the other feed sizes are capped, 640 above the width', function () {
    $specs = collect((new MediaVariantSpecificationRegistry(new AvifEncoding(available: false)))->for(MediaKind::PostImage))
        ->keyBy(fn (MediaVariantSpecification $spec): string => $spec->name->value);

    expect([$specs['post_feed_640']->maxWidth, $specs['post_feed_640']->maxHeight])->toBe([640, 1280])
        ->and([$specs['post_feed_960']->maxWidth, $specs['post_feed_960']->maxHeight])->toBe([960, 1600])
        ->and([$specs['post_feed_1280']->maxWidth, $specs['post_feed_1280']->maxHeight])->toBe([1280, 1920]);
});

it('returns the open graph variant last, in cover mode, at the exact configured share dimensions', function () {
    $specs = (new MediaVariantSpecificationRegistry(new AvifEncoding(available: false)))->for(MediaKind::PostImage);

    $openGraph = end($specs);

    // This is a plain, non-bootstrapped Unit test (no Laravel container), so
    // config/share.php is read directly rather than via the config() helper
    // — still cross-checking the two independently-declared 1200x630/jpeg
    // values so they can't silently drift apart.
    $shareConfig = require dirname(__DIR__, 4).'/config/share.php';

    expect($openGraph->name)->toBe(MediaVariantName::OpenGraph)
        ->and($openGraph->mode)->toBe(MediaResizeMode::Cover)
        ->and($openGraph->maxWidth)->toBe($shareConfig['open_graph']['width'])
        ->and($openGraph->maxHeight)->toBe($shareConfig['open_graph']['height'])
        ->and($openGraph->outputMimeType)->toBe($shareConfig['open_graph']['mime_type'])
        ->and($openGraph->quality)->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
});

it('returns the two cover-square avatar variants', function () {
    $specs = (new MediaVariantSpecificationRegistry(new AvifEncoding(available: false)))->for(MediaKind::Avatar);

    expect($specs)->toHaveCount(2);

    $names = array_map(fn (MediaVariantSpecification $spec): MediaVariantName => $spec->name, $specs);

    expect($names)->toBe([MediaVariantName::Avatar128, MediaVariantName::Avatar256]);

    foreach ($specs as $spec) {
        expect($spec->mode)->toBe(MediaResizeMode::CoverSquare)
            ->and($spec->maxWidth)->toBe($spec->maxHeight)
            ->and($spec->outputMimeType)->toBe('image/webp');
    }
});

it('adds an AVIF copy of every display variant, after all the others, where GD can write AVIF', function (MediaKind $kind, array $copies) {
    $without = registeredNames($kind, avif: false);

    expect(registeredNames($kind, avif: true))->toBe([...$without, ...$copies]);
})->with([
    // Never of the Open Graph crop, which a crawler reads as a JPEG.
    'post image' => [MediaKind::PostImage, ['post_feed_640_avif', 'post_feed_960_avif', 'post_feed_1280_avif', 'post_detail_1920_avif']],
    'avatar' => [MediaKind::Avatar, ['avatar_128_avif', 'avatar_256_avif']],
    'medal' => [MediaKind::Medal, ['medal_96_avif', 'medal_192_avif']],
]);

it('makes each AVIF copy at the size and in the mode of the variant it copies, at its own quality', function (MediaKind $kind) {
    $specs = collect((new MediaVariantSpecificationRegistry(new AvifEncoding(available: true)))->for($kind))
        ->keyBy(fn (MediaVariantSpecification $spec): string => $spec->name->value);
    $copies = $specs->filter(fn (MediaVariantSpecification $spec): bool => $spec->outputMimeType === 'image/avif');

    expect($copies)->not->toBeEmpty();

    foreach ($copies as $copy) {
        $copied = $specs[$copy->alternativeOf->value];

        expect($copied->name->avif())->toBe($copy->name)
            ->and([$copy->maxWidth, $copy->maxHeight, $copy->mode])->toBe([$copied->maxWidth, $copied->maxHeight, $copied->mode])
            ->and($copied->outputMimeType)->toBe('image/webp')
            // Below WebP's 82: AVIF looks as good at a lower number.
            ->and($copy->quality)->toBeGreaterThanOrEqual(50)->toBeLessThanOrEqual(60);
    }
})->with([MediaKind::PostImage, MediaKind::Avatar, MediaKind::Medal]);

it('lists no AVIF copy where GD cannot write AVIF', function (MediaKind $kind) {
    $mimeTypes = array_map(
        fn (MediaVariantSpecification $spec): ?string => $spec->outputMimeType,
        (new MediaVariantSpecificationRegistry(new AvifEncoding(available: false)))->for($kind),
    );

    expect($mimeTypes)->not->toContain('image/avif');
})->with([MediaKind::PostImage, MediaKind::Avatar, MediaKind::Medal]);

it('never returns duplicate variant names within a kind', function (MediaKind $kind, bool $avif) {
    $names = registeredNames($kind, $avif);

    expect($names)->toBe(array_values(array_unique($names)));
})->with([MediaKind::PostImage, MediaKind::Avatar, MediaKind::Medal])->with(['without AVIF' => false, 'with AVIF' => true]);
