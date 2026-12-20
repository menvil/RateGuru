<?php

use App\Enums\MediaVariantName;
use App\Livewire\Posts\PostViewer;
use App\Models\EngagementMedal;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\User;
use App\Support\Engagement\SiteMedals;
use App\Support\Media\MedalArtPresenter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Where a post's picture, an avatar or a medal is drawn, its AVIF copies
 * come first, as a <source type="image/avif"> in a <picture> around the
 * <img> — only once the asset has them; without, the <img> alone, as before.
 * The <img> keeps every attribute it had: a browser without AVIF reads it
 * as it did, and a test or a script that looks for it finds it.
 */

beforeEach(function () {
    Storage::fake('public');
});

/** A post whose picture has the display variants, with their AVIF copies or without. */
function postWithDisplayVariants(bool $avif, array $attributes = []): Post
{
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create();

    foreach ([MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920] as $name) {
        MediaVariant::factory()->named($name)->create(['media_asset_id' => $asset->id]);

        if ($avif) {
            MediaVariant::factory()->named($name->avif())->create(['media_asset_id' => $asset->id]);
        }
    }

    return Post::factory()->published()->create(['image_asset_id' => $asset->id, ...$attributes]);
}

it('draws the feed\'s picture with its AVIF copies first, keeping the img as it was', function () {
    $post = postWithDisplayVariants(avif: true, attributes: ['title' => 'Picture Post', 'published_at' => now()]);

    $dom = livewireDom($this->get(route('feed'))->assertOk()->getContent());
    $picture = $dom->query("//*[@data-testid='post-card-image-open']/picture")->item(0);

    expect($picture)->not->toBeNull()
        ->and($picture->getAttribute('class'))->toBe('contents');

    $source = $dom->query('./source', $picture)->item(0);
    $img = $dom->query('./img', $picture)->item(0);

    // The source before the img, the order a browser reads them in.
    expect($picture->firstElementChild->nodeName)->toBe('source')
        ->and($source->getAttribute('type'))->toBe('image/avif')
        ->and($source->getAttribute('srcset'))->toContain('.avif 640w')->toContain('.avif 960w')->toContain('.avif 1280w')
        ->and($source->getAttribute('sizes'))->toBe($img->getAttribute('sizes'))
        ->and($img->getAttribute('srcset'))->toContain('.webp 640w')->toContain('.webp 960w')->toContain('.webp 1280w')->not->toContain('.avif')
        ->and($img->getAttribute('src'))->toEndWith('.webp')
        ->and($img->getAttribute('width'))->toBe('640')
        ->and($img->getAttribute('height'))->toBe('427')
        ->and($img->getAttribute('alt'))->toBe('Picture Post')
        ->and($img->getAttribute('decoding'))->toBe('async')
        ->and($img->getAttribute('fetchpriority'))->toBe('high')
        // Its size known, it fills the box its button draws before it loads (a capped width and its aspect ratio).
        ->and($img->getAttribute('class'))->toContain('size-full')->toContain('object-contain')
        ->and($picture->parentNode->getAttribute('style'))->toContain('aspect-ratio: 640 / 427')->toContain('max-width: 100%');

    // The page's viewer, opened on it, keeps its WebP <img>: its srcset perhaps ends in the master, which has no copy.
    $viewer = livewireDom(Livewire::test(PostViewer::class)->call('show', $post->id, 1)->html());
    $fullscreen = $viewer->query("//*[@data-testid='post-card-fullscreen-image']")->item(0);

    expect($fullscreen)->not->toBeNull()
        ->and($fullscreen->parentNode->nodeName)->not->toBe('picture');
});

it('draws the img alone for a picture without AVIF copies', function () {
    postWithDisplayVariants(avif: false, attributes: ['published_at' => now()]);

    $dom = livewireDom($this->get(route('feed'))->assertOk()->getContent());

    expect($dom->query('//picture')->length)->toBe(0)
        ->and($dom->query("//*[@data-testid='post-card-image-open']/img")->item(0)?->getAttribute('srcset'))->toContain('960w');
});

it('draws the post page\'s picture with its AVIF copies first, the detail size among them', function () {
    $post = postWithDisplayVariants(avif: true);

    $dom = livewireDom($this->get(route('posts.show', $post))->assertOk()->getContent());
    $source = $dom->query("//*[@data-testid='post-show-image-open']/picture/source[@type='image/avif']")->item(0);

    expect($source?->getAttribute('srcset'))->toContain('.avif 1920w')
        ->and($dom->query("//*[@data-testid='post-show-image-open']/picture/img")->item(0)?->getAttribute('srcset'))->toContain('.webp 1920w')
        ->and($dom->query("//*[@data-testid='post-fullscreen-image']")->item(0))->not->toBeNull()
        ->and($dom->query("//*[@data-testid='post-fullscreen-image']")->item(0)->parentNode->nodeName)->not->toBe('picture');
});

it('draws an avatar with its AVIF copies first, the img still filling its circle', function () {
    $author = User::factory()->withAvatar()->create();

    foreach ([MediaVariantName::Avatar128, MediaVariantName::Avatar256, MediaVariantName::Avatar128Avif, MediaVariantName::Avatar256Avif] as $name) {
        MediaVariant::factory()->named($name)->create(['media_asset_id' => $author->fresh()->avatar_asset_id]);
    }

    $post = Post::factory()->published()->for($author)->create();

    $dom = livewireDom($this->get(route('posts.show', $post))->assertOk()->getContent());
    $picture = $dom->query("//picture[source[contains(@srcset, '128w')]]")->item(0);

    expect($picture)->not->toBeNull()
        ->and($dom->query('./source', $picture)->item(0)->getAttribute('srcset'))->toContain('.avif 128w')->toContain('.avif 256w')
        ->and($dom->query('./img', $picture)->item(0)->getAttribute('class'))->toBe('size-full object-cover')
        ->and($dom->query('./img', $picture)->item(0)->getAttribute('srcset'))->toContain('.webp 128w');
});

it('draws an avatar without AVIF copies as the img alone', function () {
    $author = User::factory()->withAvatar()->create();
    MediaVariant::factory()->named(MediaVariantName::Avatar128)->create(['media_asset_id' => $author->fresh()->avatar_asset_id]);
    $post = Post::factory()->published()->for($author)->create();

    $dom = livewireDom($this->get(route('posts.show', $post))->assertOk()->getContent());

    expect($dom->query('//picture')->length)->toBe(0)
        ->and($dom->query("//img[contains(@srcset, '128w')]")->length)->toBeGreaterThan(0);
});

it('draws a medal\'s picture with its AVIF copy first, only when it has one', function () {
    $withCopy = view('engagement.medal-art', ['art' => '/medal.webp', 'artAvif' => '/medal.avif', 'tier' => 0, 'size' => 96, 'alt' => 'Medal'])->render();
    $without = view('engagement.medal-art', ['art' => '/medal.webp', 'tier' => 0, 'size' => 96, 'alt' => 'Medal'])->render();

    $dom = livewireDom($withCopy);

    expect($dom->query("//picture/source[@type='image/avif']")->item(0)?->getAttribute('srcset'))->toBe('/medal.avif')
        ->and($dom->query('//picture/img')->item(0)?->getAttribute('src'))->toBe('/medal.webp')
        ->and($dom->query('//picture/img')->item(0)?->getAttribute('width'))->toBe('96')
        ->and(livewireDom($without)->query('//picture')->length)->toBe(0)
        ->and(livewireDom($without)->query('//img')->item(0)?->getAttribute('src'))->toBe('/medal.webp');
});

it('reads the AVIF copy of the square a medal is drawn from, and none while it is drawn from the upload', function () {
    $asset = MediaAsset::factory()->create(['kind' => 'medal', 'path' => 'media/medals/m.png']);
    $presenter = app(MedalArtPresenter::class);

    expect($presenter->avifUrl($asset->load('variants')))->toBeNull();

    MediaVariant::factory()->named(MediaVariantName::Medal96)->create(['media_asset_id' => $asset->id]);
    MediaVariant::factory()->named(MediaVariantName::Medal192)->create(['media_asset_id' => $asset->id]);
    $copy = MediaVariant::factory()->named(MediaVariantName::Medal96Avif)->create(['media_asset_id' => $asset->id]);
    $asset->load('variants');

    expect($presenter->avifUrl($asset, 48))->toBe(Storage::disk('public')->url($copy->path))
        // The 192 square has no copy yet.
        ->and($presenter->avifUrl($asset, 96))->toBeNull();

    $medal = EngagementMedal::query()->create([
        'key' => 'test-art',
        'name' => 'Test Art',
        'type' => EngagementMedal::ONCE,
        'status' => EngagementMedal::ACTIVE,
        'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]]],
        'xp' => 10,
        'art_asset_id' => $asset->id,
    ])->load('artAsset.variants', 'tiers');

    expect(app(SiteMedals::class)->present($medal, size: 48)['artAvif'])->toBe(Storage::disk('public')->url($copy->path));
});
