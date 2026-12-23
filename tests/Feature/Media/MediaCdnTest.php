<?php

use App\Actions\Media\ChooseMediaStoreAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Enums\MediaStoreProvider;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Livewire\Admin\MediaStores;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaStore;
use App\Models\Post;
use App\Models\User;
use App\Services\Media\MediaCdn;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaVariantWriter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Cloudflare keeps the pictures it gives out, so one hidden, erased or purged is not gone until it has forgotten them
 * too (docs/architecture/media.md, "Stores").
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->cloudflareSays = ['success' => true];
    Http::fake([
        '*.r2.cloudflarestorage.com/*' => Http::response('', 403),
        'api.cloudflare.com/*' => fn () => Http::response($this->cloudflareSays, $this->cloudflareSays['success'] ? 200 : 403),
    ]);
    $this->cloud = cloudServiceInMemory();
    $this->admin = User::factory()->admin()->create();
});

/** @return list<string> every address Cloudflare was asked to forget */
function forgottenAddresses(): array
{
    return Http::recorded(fn (HttpRequest $request): bool => str_starts_with($request->url(), 'https://api.cloudflare.com/'))
        ->flatMap(fn (array $asked): array => $asked[0]->data()['files'])->unique()->values()->all();
}

/** A picture at R2 with one size of it, and a hidden post that shows it. */
function hiddenPostsPictureAtR2(User $admin, object $cloud): MediaAsset
{
    connectR2($admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $asset = uploadedPicture($admin);
    app(MediaVariantWriter::class)->write($asset, $cloud->files["rg-media/{$asset->path}"], variantSpec());
    Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);

    return $asset->load('variants');
}

it('has Cloudflare forget a hidden picture and each of its sizes, once they are gone', function () {
    $asset = hiddenPostsPictureAtR2($this->admin, $this->cloud);
    $open = [$asset->path, $asset->variants->sole()->path];

    expect(app(MediaLifecycleService::class)->withdraw($asset))->toBeTrue()
        ->and(forgottenAddresses())->toContain(...array_map(fn (string $path): string => "https://media.example.com/{$path}", $open));
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('0a', 16).'/purge_cache' && $request->hasHeader('Authorization', 'Bearer cache-token'));
});

it('does not count a picture as hidden or erased until Cloudflare has forgotten it, and asks again', function () {
    Exceptions::fake();
    $asset = hiddenPostsPictureAtR2($this->admin, $this->cloud);
    $this->cloudflareSays = ['success' => false, 'errors' => [['message' => 'Authentication error']]];
    $media = app(MediaLifecycleService::class);

    expect($media->withdraw($asset))->toBeFalse()
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and($media->withdraw($asset))->toBeFalse();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'Authentication error') && ! str_contains($exception->getMessage(), 'cache-token'));

    $erasure = DB::transaction(fn () => app(MediaEraser::class)->record($asset->fresh(), null));
    expect(app(MediaEraser::class)->finish($erasure))->toBeFalse()
        ->and(MediaErasure::query()->sole()->finished_at)->toBeNull();

    $this->cloudflareSays = ['success' => true];
    $this->artisan('media:finish-erasures')->assertSuccessful();
    expect(MediaErasure::query()->sole()->finished_at)->not->toBeNull();
});

it('asks nothing of Cloudflare while the site keeps its media on this server', function () {
    connectR2($this->admin);
    Http::fake();
    $asset = uploadedPicture($this->admin);
    Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);

    expect(app(MediaLifecycleService::class)->withdraw($asset))->toBeTrue()
        ->and(forgottenAddresses())->toBe([]);
});

it('forgets a hundred addresses at a time, each once', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);

    app(MediaCdn::class)->forget([...array_map(fn (int $number): string => "media/{$number}.jpg", range(1, 150)), 'media/1.jpg']);

    expect(forgottenAddresses())->toHaveCount(150);
    Http::assertSentCount(3);
});

it('takes the zone and its token with the connection, tries them, and keeps the media at R2 only with them', function () {
    $save = app(SaveMediaStoreAction::class);
    $save->handle($this->admin, MediaStoreProvider::CloudflareR2, r2Draft(cdnZone: '', cdnToken: ''), 0);
    expect(MediaStore::query()->sole()->credentials)->not->toHaveKey('cdn')
        ->and(fn () => app(ChooseMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::CloudflareR2))->toThrow(CannotManageMediaStoreException::class, 'a hidden picture stays open at its address');

    keepMediaAt(null);
    $this->cloudflareSays = ['success' => false, 'errors' => [['message' => 'Unable to purge, zone not found']]];
    $version = MediaStore::query()->sole()->lock_version;
    expect(fn () => $save->handle($this->admin, MediaStoreProvider::CloudflareR2, r2Draft(), $version))->toThrow(CannotManageMediaStoreException::class, 'zone not found');

    $this->cloudflareSays = ['success' => true];
    $this->actingAs($this->admin);
    Livewire::test(MediaStores::class)
        ->call('edit', 'r2')
        ->set('form.cdn_zone', 'not a zone')
        ->call('save')
        ->assertHasErrors(['form.cdn_zone'])
        ->set('form.cdn_zone', str_repeat('0b', 16))
        ->set('form.cdn_token', 'typed-token')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editing', null)
        ->call('edit', 'r2')
        ->assertSet('form.cdn_token', '')
        ->assertDontSee('typed-token')
        ->call('save')
        ->assertSet('editing', null);
    expect(MediaStore::query()->sole()->credentials['cdn'])->toBe(['zone' => str_repeat('0b', 16), 'token' => 'typed-token']);
});
