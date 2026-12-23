<?php

use App\Actions\Media\ChooseMediaStoreAction;
use App\Actions\Media\StartMediaCopyAction;
use App\Enums\MediaStatus;
use App\Enums\MediaStoreProvider;
use App\Enums\MediaType;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Jobs\CopyMediaToStoreJob;
use App\Livewire\Admin\MediaStores;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaStoreCopy;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaRowNames;
use App\Services\Media\MediaStoreComparison;
use App\Support\Media\MediaQueue;
use App\Support\Settings\ProjectSettingsManager;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fixtures\S3InMemory;
use Tests\TestCase;

/*
 * Moving the site's media between stores (docs/architecture/media.md, "Moving between stores"): what rows call their
 * disks, copying every file, and what a store still lacks.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Http::fake(['*.r2.cloudflarestorage.com/*' => Http::response('', 403)]);
    $this->cloud = cloudServiceInMemory();
    $this->admin = User::factory()->admin()->create();
});

/** A picture with a size of it, a hidden one, and a video whose original is kept: every kind of file a row names. */
function mediaOfEveryKind(User $owner): array
{
    $picture = uploadedPicture($owner);
    $size = MediaVariant::factory()->create(['media_asset_id' => $picture->id, 'disk' => 'public', 'path' => 'media/post-images/pic/640.webp', 'byte_size' => 7, 'checksum_sha256' => hash('sha256', 'smaller')]);
    Storage::disk('public')->put($size->path, 'smaller');
    $hidden = createReadyPostAsset(path: 'media/withdrawn/media/post-images/hidden.jpg', masterBytes: 'hidden');
    $hidden->update(['disk' => 'local', 'byte_size' => 6, 'checksum_sha256' => hash('sha256', 'hidden')]);
    Storage::disk('public')->delete($hidden->path);
    Storage::disk('local')->put($hidden->path, 'hidden');
    $video = MediaAsset::factory()->create(['media_type' => MediaType::Video, 'disk' => 'public', 'path' => 'media/post-videos/v/master-0a0a0a0a0a0a.mp4', 'byte_size' => 5, 'checksum_sha256' => hash('sha256', 'video'), 'metadata' => ['original' => ['disk' => 'local', 'path' => 'media/originals/v.mov']]]);
    Storage::disk('public')->put($video->path, 'video');
    Storage::disk('local')->put('media/originals/v.mov', 'as it was uploaded');

    return ['picture' => $picture, 'size' => $size, 'hidden' => $hidden, 'video' => $video];
}

it('has rows name the site’s store without moving a file, and names them back', function () {
    $media = mediaOfEveryKind($this->admin);
    $erasure = MediaErasure::query()->create(['media_asset_id' => 999, 'files' => [['disk' => 'public', 'path' => 'media/post-images/gone.jpg']], 'requested_at' => now()]);
    $before = MediaAsset::query()->orderBy('id')->get()->toArray();
    $files = [Storage::disk('public')->allFiles(), Storage::disk('local')->allFiles()];

    $this->artisan('media:name-by-store')->expectsOutputToContain('0 still name this server’s disks.')->assertSuccessful();

    expect($media['picture']->fresh()->disk)->toBe('media-public')
        ->and($media['size']->fresh()->disk)->toBe('media-public')
        ->and($media['hidden']->fresh()->disk)->toBe('media-private')
        ->and($media['video']->fresh()->metadata['original']['disk'])->toBe('media-private')
        ->and($erasure->fresh()->files[0]['disk'])->toBe('media-public')
        ->and(app(ProjectSettingsManager::class)->current()->mediaStore())->toBe(MediaStoreProvider::Server)
        ->and(uploadedPicture($this->admin)->disk)->toBe('media-public')
        ->and(Storage::disk('public')->allFiles())->toContain(...$files[0])
        ->and(app(MediaStoreComparison::class)->with(MediaStoreProvider::Server)->isNone())->toBeTrue();

    MediaAsset::query()->latest('id')->first()->forceDelete();
    $this->artisan('media:name-by-store', ['--back' => true])->assertSuccessful();

    expect(MediaAsset::query()->orderBy('id')->get()->toArray())->toBe($before)
        ->and($erasure->fresh()->files[0]['disk'])->toBe('public')
        ->and(app(ProjectSettingsManager::class)->current()->mediaStore())->toBeNull();
});

it('renames nothing while the site keeps its media at another store', function () {
    connectR2($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);

    foreach ([[], ['--back' => true]] as $options) {
        $this->artisan('media:name-by-store', $options)->expectsOutputToContain('The site keeps its media at Cloudflare R2')->assertFailed();
    }

    expect(app(MediaRowNames::class)->left())->toBe(0);
});

it('copies every file a store lacks, each to its place, and passes by those it has', function () {
    connectR2($this->admin);
    $media = mediaOfEveryKind($this->admin);

    $this->artisan('media:copy-to', ['store' => 'r2', '--compare' => true])->expectsOutputToContain('Cloudflare R2 has 0 of the site’s 5 files; 5 are missing')->assertFailed();
    $this->artisan('media:copy-to', ['store' => 'r2'])
        ->expectsOutputToContain('Copied 5 files to Cloudflare R2; 0 would not go; 0 the site has no more were taken away.')
        ->expectsOutputToContain('has 5 of the site’s 5 files; 0 are missing')
        ->assertSuccessful();

    expect($this->cloud->in('rg-media'))->toEqualCanonicalizing([$media['picture']->path, $media['size']->path, $media['video']->path])
        ->and($this->cloud->in('rg-private'))->toEqualCanonicalizing([$media['hidden']->path, 'media/originals/v.mov'])
        ->and($this->cloud->files['rg-media/'.$media['picture']->path])->toBe(Storage::disk('public')->get($media['picture']->path));

    $this->cloud->requests = [];
    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Copied 0 files')->assertSuccessful();
    expect(collect($this->cloud->requests)->map->getMethod()->unique()->all())->toBe(['GET']);
});

it('copies back to this server from a store', function () {
    connectR2($this->admin);
    $this->artisan('media:name-by-store')->assertSuccessful();
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    $picture = uploadedPicture($this->admin);
    expect(Storage::disk('public')->exists($picture->path))->toBeFalse();

    $this->artisan('media:copy-to', ['store' => 'server'])->expectsOutputToContain('Copied 1 files to This server')->assertSuccessful();

    expect(Storage::disk('public')->get($picture->path))->toBe($this->cloud->files['rg-media/'.$picture->path]);
});

it('copies no damaged file, writes over none, and goes on to the next', function () {
    connectR2($this->admin);
    [$damaged, $other, $fine] = [uploadedPicture($this->admin), uploadedPicture($this->admin), uploadedPicture($this->admin)];
    Storage::disk('public')->put($damaged->path, str_repeat('x', $damaged->byte_size));
    $this->cloud->files['rg-media/'.$other->path] = 'another file under its name';

    $this->artisan('media:copy-to', ['store' => 'r2'])
        ->expectsOutputToContain('its fingerprint is another')
        ->expectsOutputToContain('There is another file at the store under this name')
        ->expectsOutputToContain('Copied 1 files to Cloudflare R2; 2 would not go;')
        ->expectsOutputToContain('has 1 of the site’s 3 files; 1 are missing, 1 are of another length')
        ->assertFailed();

    expect($this->cloud->files['rg-media/'.$other->path])->toBe('another file under its name')
        ->and($this->cloud->files)->toHaveKey('rg-media/'.$fine->path)->not->toHaveKey('rg-media/'.$damaged->path);
});

it('stops at a store that does not answer, and at its time', function () {
    connectR2($this->admin);

    foreach (range(1, 12) as $ignored) {
        uploadedPicture($this->admin);
    }

    $this->cloud->onPut = fn () => $this->cloud->refused(503, 'SlowDown');
    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Copied 0 files to Cloudflare R2; 10 would not go;')->assertFailed();

    $this->artisan('media:copy-to', ['store' => 'nowhere'])->expectsOutputToContain('No such store')->assertFailed();
});

it('asks for no file a row has none of', function () {
    connectR2($this->admin);
    MediaAsset::factory()->create(['status' => MediaStatus::Failed, 'media_type' => MediaType::Video, 'metadata' => ['files_removed_at' => now()->toIso8601String()]]);
    MediaAsset::factory()->create(['status' => MediaStatus::Processing, 'media_type' => MediaType::Video, 'metadata' => ['import' => ['url' => 'https://example.test/v']]]);

    expect(app(MediaStoreComparison::class)->with(MediaStoreProvider::CloudflareR2)->files)->toBe(0);
});

it('takes away from the store what was hidden, erased or purged since it was copied', function () {
    connectR2($this->admin);
    [$hidden, $purged, $stays] = [uploadedPicture($this->admin), uploadedPicture($this->admin), uploadedPicture($this->admin)];
    $this->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();
    Post::factory()->create(['image_asset_id' => $hidden->id, 'status' => PostStatus::Hidden]);
    app(MediaLifecycleService::class)->withdraw($hidden);
    $purged->forceDelete();

    $this->artisan('media:copy-to', ['store' => 'r2', '--compare' => true])->expectsOutputToContain('2 the site has no more')->assertFailed();
    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Copied 1 files to Cloudflare R2; 0 would not go; 2 the site has no more were taken away.')->assertSuccessful();

    expect($this->cloud->in('rg-media'))->toBe([$stays->path])
        ->and($this->cloud->in('rg-private'))->toBe([$hidden->fresh()->path]);
});

it('takes away nothing when it would be too much', function () {
    connectR2($this->admin);

    foreach (range(1, 201) as $number) {
        $this->cloud->files["rg-media/media/post-images/{$number}.jpg"] = 'x';
    }

    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('has 201 files the site has no more, too many to take away unasked')->assertFailed();
    expect($this->cloud->files)->toHaveCount(201);
});

/** The media address, answering from a store's open place. */
function mediaAddressLeadsTo(S3InMemory $cloud, string $bucket): void
{
    Http::fake(['media.example.com/*' => function (HttpRequest $request) use ($cloud, $bucket) {
        $file = $cloud->files[$bucket.parse_url($request->url(), PHP_URL_PATH)] ?? null;

        return Http::response($file ?? '', $file === null ? 404 : 200);
    }]);
}

it('copies in the background from Settings → Media, and says how far it is', function () {
    connectR2($this->admin);
    [$picture] = [uploadedPicture($this->admin), uploadedPicture($this->admin)];
    $this->actingAs($this->admin);

    Livewire::test(MediaStores::class)
        ->assertDontSee('Copying')
        ->call('copyTo', 'r2')
        ->assertDispatched('rg-admin-toast', tone: 'success')
        ->assertSee('2 new of 2 files.')
        ->assertDontSeeHtml('wire:poll');
    expect($this->cloud->in('rg-media'))->toContain($picture->path);

    Queue::fake();
    $page = Livewire::test(MediaStores::class)->call('copyTo', 'r2')->assertSee('Copying: 0 files so far.')->assertSeeHtml('wire:poll.5s');
    Queue::assertPushedOn(config('queue.connections.'.MediaQueue::connection().'.queue'), CopyMediaToStoreJob::class);
    $page->call('copyTo', 'r2')->assertDispatched('rg-admin-toast', tone: 'error');
    $this->travel(MediaStoreCopy::SILENT_MINUTES + 1)->minutes();
    $page->call('$refresh')->assertSee('Copying stopped answering')->call('copyTo', 'r2')->assertSee('Copying: 0 files so far.');
});

it('names the file that would not go, and does not try it for ever', function () {
    connectR2($this->admin);
    $picture = uploadedPicture($this->admin);
    Storage::disk('public')->put($picture->path, str_repeat('x', $picture->byte_size));
    $this->actingAs($this->admin);

    Livewire::test(MediaStores::class)->call('copyTo', 'r2')->assertSee('1 would not go.')->assertSee('its fingerprint is another');
    expect(MediaStoreCopy::query()->sole()->finished_at)->not->toBeNull();
});

it('keeps the media at a store that has every file and the address leads to, with what came meanwhile', function () {
    connectR2($this->admin);
    ProjectSettings::query()->update(['media_url' => 'https://media.example.com']);
    app(ProjectSettingsManager::class)->flush();
    mediaAddressLeadsTo($this->cloud, 'rg-media');
    $picture = uploadedPicture($this->admin);
    $this->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();
    $this->actingAs($this->admin);
    // Uploaded to this server while the store was being asked.
    $meanwhile = null;
    $this->cloud->onPut = function (string $key) use (&$meanwhile): ?PromiseInterface {
        $meanwhile ??= str_contains($key, 'connection-check') ? uploadedPicture($this->admin) : null;

        return null;
    };

    Livewire::test(MediaStores::class)
        ->call('askToChoose', 'r2')
        ->assertSee('Keep pictures and video at Cloudflare R2?')
        ->call('choose')
        ->assertSet('problem', null)
        ->assertSet('choosing', null)
        ->assertDispatched('rg-admin-toast', tone: 'success');

    expect(app(ProjectSettingsManager::class)->current()->mediaStore())->toBe(MediaStoreProvider::CloudflareR2)
        ->and([$picture->fresh()->disk, $meanwhile->fresh()->disk])->toBe(['media-public', 'media-public'])
        ->and($this->cloud->in('rg-media'))->toEqualCanonicalizing([$picture->path, $meanwhile->path])
        // Left where it was: a copy, until somebody deletes it.
        ->and(Storage::disk('public')->exists($picture->path))->toBeTrue();

    $next = uploadedPicture($this->admin);
    expect($this->cloud->in('rg-media'))->toContain($next->path)
        ->and(Storage::disk('public')->exists($next->path))->toBeFalse();
});

it('leaves the site where it is while a store is not ready for it', function (Closure $given, string $said) {
    connectR2($this->admin);
    ProjectSettings::query()->update(['media_url' => 'https://media.example.com']);
    app(ProjectSettingsManager::class)->flush();
    uploadedPicture($this->admin);
    $given($this);
    $this->actingAs($this->admin);

    Livewire::test(MediaStores::class)->call('askToChoose', 'r2')->call('choose')->assertSee($said)->assertSet('choosing', 'r2');

    expect(app(ProjectSettingsManager::class)->current()->mediaStore())->not->toBe(MediaStoreProvider::CloudflareR2);
})->with([
    'a file is missing' => [fn (TestCase $test) => mediaAddressLeadsTo($test->cloud, 'rg-media'), '1 of the site’s 1 files aren’t at Cloudflare R2 yet'],
    'it has one the site has no more' => [function (TestCase $test): void {
        mediaAddressLeadsTo($test->cloud, 'rg-media');
        $test->artisan('media:copy-to', ['store' => 'r2']);
        $test->cloud->files['rg-media/media/post-images/erased.jpg'] = 'x';
    }, 'has 1 files the site has no more'],
    'the address leads elsewhere' => [function (TestCase $test): void {
        mediaAddressLeadsTo($test->cloud, 'another-bucket');
        $test->artisan('media:copy-to', ['store' => 'r2']);
    }, 'https://media.example.com doesn’t lead to Cloudflare R2'],
    'there is no address' => [function (): void {
        ProjectSettings::query()->update(['media_url' => null]);
        app(ProjectSettingsManager::class)->flush();
    }, 'Save a media address first'],
]);

it('lets nobody but an administrator copy or choose', function () {
    connectR2($this->admin);
    $moderator = User::factory()->moderator()->create();

    expect(fn () => app(StartMediaCopyAction::class)->handle($moderator, MediaStoreProvider::CloudflareR2))->toThrow(CannotManageMediaStoreException::class, 'can’t change')
        ->and(fn () => app(ChooseMediaStoreAction::class)->handle($moderator, MediaStoreProvider::CloudflareR2))->toThrow(CannotManageMediaStoreException::class, 'can’t change')
        ->and(MediaStoreCopy::query()->count())->toBe(0);
});
