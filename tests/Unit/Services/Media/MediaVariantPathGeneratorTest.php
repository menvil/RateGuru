<?php

use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Services\Media\MediaVariantPathGenerator;

it('nests a variant under the master path with its own extension stripped, named by what is in it', function () {
    $asset = MediaAsset::factory()->postImage()->make([
        'path' => 'posts/2026/08/abc-123.jpg',
    ]);

    $path = (new MediaVariantPathGenerator)->generate($asset, MediaVariantName::PostFeed640, 'jpg', str_repeat('0a', 32));

    expect($path)->toBe('posts/2026/08/abc-123/post_feed_640-0a0a0a0a0a0a.jpg');
});

it('gives the same content the same path, and another content another', function () {
    $asset = MediaAsset::factory()->avatar()->make([
        'path' => 'avatars/7/def-456.png',
    ]);

    $generator = new MediaVariantPathGenerator;

    $first = $generator->generate($asset, MediaVariantName::Avatar128, 'png', hash('sha256', 'one'));

    expect($generator->generate($asset, MediaVariantName::Avatar128, 'png', hash('sha256', 'one')))->toBe($first)
        ->and($generator->generate($asset, MediaVariantName::Avatar128, 'png', hash('sha256', 'another')))->not->toBe($first);
});

it('produces distinct paths for distinct variant names on the same asset', function () {
    $asset = MediaAsset::factory()->postImage()->make([
        'path' => 'posts/2026/08/abc-123.jpg',
    ]);

    $generator = new MediaVariantPathGenerator;

    $feed640 = $generator->generate($asset, MediaVariantName::PostFeed640, 'jpg', hash('sha256', 'one'));
    $detail1920 = $generator->generate($asset, MediaVariantName::PostDetail1920, 'jpg', hash('sha256', 'one'));

    expect($feed640)->not->toBe($detail1920);
});
