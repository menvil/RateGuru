<?php

use App\Enums\MediaVariantName;
use App\Enums\PostImageContext;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\User;
use App\Services\Media\MediaVariantGenerator;
use App\Support\Media\AvatarUrlResolver;
use App\Support\Media\MedalArtPresenter;
use App\Support\Media\PostImagePresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * A row whose name this code does not know — one a later version wrote, met
 * after rolling back past it — is read with no name and passed over like a
 * variant not made: it must never take a page down, as an enum cast that
 * throws on it did.
 */

beforeEach(function () {
    Storage::fake('public');
});

/** A variant row under a name no MediaVariantName has. */
function variantNamedLater(MediaAsset $asset, string $name = 'post_feed_3000', int $width = 3000): void
{
    DB::table('media_variants')->insert([
        'media_asset_id' => $asset->id,
        'name' => $name,
        'disk' => 'public',
        'path' => "posts/variants/{$name}.webp",
        'mime_type' => 'image/webp',
        'extension' => 'webp',
        'byte_size' => 1000,
        'width' => $width,
        'height' => 2000,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Storage::disk('public')->put("posts/variants/{$name}.webp", 'later');
}

it('reads a row with a name it does not know as one with no name, and keeps the name it was stored under', function () {
    $asset = MediaAsset::factory()->postImage()->create();
    variantNamedLater($asset);

    $variant = MediaVariant::query()->firstOrFail();

    expect($variant->name)->toBeNull()
        ->and($variant->storedName())->toBe('post_feed_3000')
        ->and(MediaVariant::byName($asset->variants)->all())->toBe([]);
});

it('presents a post\'s picture from the variants it knows, passing over the rest', function (PostImageContext $context) {
    $post = postWithVariants([
        MediaVariantName::PostFeed640->value => [640, 427],
        MediaVariantName::PostFeed1280->value => [1280, 853],
        MediaVariantName::PostDetail1920->value => [1920, 1280],
    ]);
    variantNamedLater($post->imageAsset);
    variantNamedLater($post->imageAsset, 'post_feed_3000_avif');
    $post->load('imageAsset.variants');
    $presenter = app(PostImagePresenter::class);

    $image = $presenter->responsive($post, $context);

    // The unknown variants' own file names: the original's name is random and may hold any digits.
    expect($image->srcset)->not->toContain('post_feed_3000')
        ->and($image->avifSrcset)->toBeNull()
        ->and((string) $presenter->thumbnailUrl($post))->not->toContain('post_feed_3000')
        ->and((string) $presenter->shareUrl($post))->not->toContain('post_feed_3000')
        ->and((string) $presenter->openGraph($post)?->url)->not->toContain('post_feed_3000');
})->with([PostImageContext::Feed, PostImageContext::Standalone, PostImageContext::Fullscreen]);

it('presents an avatar and a medal from the squares it knows', function () {
    $user = User::factory()->withAvatar()->create();
    $avatar = $user->fresh()->avatarAsset;
    MediaVariant::factory()->named(MediaVariantName::Avatar128)->create(['media_asset_id' => $avatar->id]);
    variantNamedLater($avatar, 'avatar_512', 512);
    $medal = MediaAsset::factory()->create(['kind' => 'medal']);
    variantNamedLater($medal, 'medal_384', 384);

    // The unknown square's own file name: the known one's is random and may hold any digits.
    expect(app(AvatarUrlResolver::class)->responsive($user->fresh()->load('avatarAsset.variants'))->srcset)->toContain('128w')->not->toContain('avatar_512')
        ->and(app(MedalArtPresenter::class)->url($medal->load('variants')))->toBe(Storage::disk('public')->url($medal->path))
        ->and(app(MedalArtPresenter::class)->avifUrl($medal))->toBeNull();
});

it('counts the variants it knows as missing or made, whatever else the asset has', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create();
    variantNamedLater($asset, 'post_feed_640');

    expect(fn () => app(MediaVariantGenerator::class)->missing($asset->load('variants')))->not->toThrow(Throwable::class);

    variantNamedLater($asset, 'post_feed_3000');

    expect(array_map(fn ($specification): string => $specification->name->value, app(MediaVariantGenerator::class)->missing($asset->fresh()->load('variants'))))
        ->toBe(['post_feed_960', 'post_feed_1280', 'post_detail_1920', 'open_graph']);
});

it('draws the feed and a post\'s page for a picture that has one', function () {
    $post = postWithVariants([MediaVariantName::PostFeed640->value => [640, 427]]);
    $post->update(['published_at' => now()]);
    variantNamedLater($post->imageAsset);

    $this->get(route('feed'))->assertOk()->assertDontSee('post_feed_3000');
    $this->get(route('posts.show', $post))->assertOk()->assertDontSee('post_feed_3000');
});
