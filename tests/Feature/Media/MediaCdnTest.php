<?php

use App\Actions\Media\ChooseMediaStoreAction;
use App\Actions\Media\SaveMediaStoreAction;
use App\Actions\Settings\SaveProjectSettingsAction;
use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Filament\Pages\ProjectSettingsPage;
use App\Jobs\ForgetMediaAddressesJob;
use App\Livewire\Admin\MediaStores;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaStore;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Services\Media\MediaCdn;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaVariantWriter;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\SiteOrigin;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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

/** @return Collection<int, HttpRequest> each request asking Cloudflare to forget addresses, in order */
function cloudflarePurges(): Collection
{
    return Http::recorded(fn (HttpRequest $request): bool => str_starts_with($request->url(), 'https://api.cloudflare.com/'))
        ->map(fn (array $asked): HttpRequest => $asked[0])->values();
}

/** @return list<string> every address Cloudflare was asked to forget */
function forgottenAddresses(): array
{
    return cloudflarePurges()->flatMap(fn (HttpRequest $request): array => array_filter($request->data()['files'], is_string(...)))->unique()->values()->all();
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
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('0a', 16).'/purge_cache' && $request->hasHeader('Authorization', 'Bearer cache-token')
        // What a page of the site read of it, to share it, is kept apart.
        && in_array(['url' => "https://media.example.com/{$open[0]}", 'headers' => ['Origin' => SiteOrigin::current()]], $request['files'], true));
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

it('asks Cloudflare before the site keeps its media there too, since the address may lead there by then, and waits for nothing', function () {
    $hide = function (): bool {
        $asset = uploadedPicture($this->admin);
        Post::factory()->create(['image_asset_id' => $asset->id, 'status' => PostStatus::Hidden]);

        return app(MediaLifecycleService::class)->withdraw($asset);
    };
    keepMediaAt(null);

    expect($hide())->toBeTrue()->and(forgottenAddresses())->toBe([]);

    connectR2($this->admin);
    expect($hide())->toBeTrue()->and(forgottenAddresses())->toHaveCount(3);

    $this->cloudflareSays = ['success' => false, 'errors' => [['message' => 'not part of your zone']]];
    expect($hide())->toBeTrue();
});

it('has Cloudflare forget what the copying takes away from the store', function () {
    keepMediaAt(null);
    connectR2($this->admin);
    $erased = uploadedPicture($this->admin);
    $this->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();
    $erased->forceDelete();
    $this->travel(2)->hours();

    $this->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();

    expect($this->cloud->in('rg-media'))->toBe([])
        ->and(forgottenAddresses())->toContain("https://media.example.com/{$erased->path}");
});

it('asks Cloudflare again later when it did not forget what is gone already', function () {
    Exceptions::fake();
    $asset = hiddenPostsPictureAtR2($this->admin, $this->cloud);
    $open = $asset->path;
    $this->cloudflareSays = ['success' => false, 'errors' => [['message' => 'try again later']]];
    Queue::fake();

    expect(app(MediaLifecycleService::class)->withdraw($asset))->toBeFalse()
        ->and($this->cloud->in('rg-media'))->toBe([]);
    $job = Queue::pushed(ForgetMediaAddressesJob::class)->first(fn (ForgetMediaAddressesJob $job): bool => in_array($open, $job->paths, true));
    // Until it does: the job fails with it, and is tried again.
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'did not forget');

    // Of the address it was open at, though the site has another by then.
    app(ProjectSettingsManager::class)->lockedRow()->forceFill(['media_url' => 'https://pictures.example.com'])->save();
    app(ProjectSettingsManager::class)->flush();
    $this->cloudflareSays = ['success' => true];
    app()->call([$job, 'handle']);
    expect(forgottenAddresses())->not->toBe([])->each->toStartWith('https://media.example.com/');
});

it('has Cloudflare forget a picture put back, whose address a look while it was hidden left answering "not found"', function () {
    $asset = hiddenPostsPictureAtR2($this->admin, $this->cloud);
    $open = array_map(fn (string $path): string => "https://media.example.com/{$path}", [$asset->path, $asset->variants->sole()->path]);
    $media = app(MediaLifecycleService::class);
    expect($media->withdraw($asset))->toBeTrue();
    Post::query()->where('image_asset_id', $asset->id)->update(['status' => PostStatus::Published]);
    $before = cloudflarePurges()->count();

    expect($media->reinstate($asset))->toBeTrue()
        ->and(cloudflarePurges()->count())->toBeGreaterThan($before)
        ->and(array_filter(cloudflarePurges()->last()['files'], is_string(...)))->toContain(...$open);
});

it('puts a picture back without waiting on Cloudflare, which is asked in the background, and again there until it forgets', function () {
    $asset = hiddenPostsPictureAtR2($this->admin, $this->cloud);
    $open = $asset->path;
    $media = app(MediaLifecycleService::class);
    expect($media->withdraw($asset))->toBeTrue();
    Post::query()->where('image_asset_id', $asset->id)->update(['status' => PostStatus::Published]);
    $before = cloudflarePurges()->count();
    Queue::fake();

    expect($media->reinstate($asset))->toBeTrue()
        ->and($asset->fresh())->visibility->toBe(MediaVisibility::Public)->path->toBe($open)
        ->and($this->cloud->files)->toHaveKey("rg-media/{$open}")
        ->and(cloudflarePurges())->toHaveCount($before);
    $job = Queue::pushed(ForgetMediaAddressesJob::class)->sole(fn (ForgetMediaAddressesJob $job): bool => in_array($open, $job->paths, true));

    $this->cloudflareSays = ['success' => false, 'errors' => [['message' => 'try again later']]];
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'did not forget');
    $refused = cloudflarePurges()->count();
    $this->cloudflareSays = ['success' => true];
    app()->call([$job, 'handle']);
    expect(cloudflarePurges())->toHaveCount($refused + 1)
        ->and(array_filter(cloudflarePurges()->last()['files'], is_string(...)))->toContain("https://media.example.com/{$open}");
});

it('forgets fifty addresses at a time, each once', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);

    app(MediaCdn::class)->forget([...array_map(fn (int $number): string => "media/{$number}.jpg", range(1, 150)), 'media/1.jpg']);

    expect(forgottenAddresses())->toHaveCount(150);
    // One of them as the connection was made.
    Http::assertSentCount(1 + 3);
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

it('keeps the zone and the token, and the address, for as long as the site keeps its media at R2', function () {
    connectR2($this->admin);
    ProjectSettings::query()->update(['media_url' => 'https://media.example.com']);
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $this->actingAs($this->admin);

    expect(fn () => app(SaveMediaStoreAction::class)->handle($this->admin, MediaStoreProvider::CloudflareR2, r2Draft(cdnZone: '', cdnToken: ''), MediaStore::query()->sole()->lock_version))
        ->toThrow(CannotManageMediaStoreException::class, 'the site keeps its media here')
        ->and(MediaStore::query()->sole()->credentials)->toHaveKey('cdn');

    Livewire::test(ProjectSettingsPage::class, ['tab' => 'media'])
        ->set('data.media_url', '')
        ->dispatch('save-project-settings')
        ->assertHasErrors(['data.media_url' => 'required'])
        ->assertSee('they are served from this address alone');
    expect(ProjectSettings::query()->sole()->media_url)->toBe('https://media.example.com');
});

it('comes back for a size made after the erasure was recorded, should Cloudflare not answer the first time', function () {
    Exceptions::fake();
    $asset = hiddenPostsPictureAtR2($this->admin, $this->cloud);
    $size = $asset->variants->sole();
    $erasure = MediaErasure::query()->create(['media_asset_id' => $asset->id, 'files' => [['disk' => $asset->disk, 'path' => $asset->path]], 'requested_at' => now()]);
    $this->cloudflareSays = ['success' => false, 'errors' => [['message' => 'Rate limited']]];
    expect(app(MediaEraser::class)->finish($erasure))->toBeFalse();

    $this->cloudflareSays = ['success' => true];
    expect(app(MediaEraser::class)->finish($erasure))->toBeTrue()
        ->and(collect(cloudflarePurges()->last()['files']))->toContain("https://media.example.com/{$size->path}");
});

it('keeps the address a store’s pictures come from, whatever a page read before the move says', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);

    expect(fn () => app(SaveProjectSettingsAction::class)->handle(['media_url' => null]))->toThrow(InvalidArgumentException::class, 'cannot be taken out')
        ->and(ProjectSettings::query()->sole()->media_url)->toBe('https://media.example.com');
});
