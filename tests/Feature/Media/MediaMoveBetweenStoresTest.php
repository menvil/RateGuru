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
use App\Models\MediaStore;
use App\Models\MediaStoreCopy;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Services\Media\MediaEraser;
use App\Services\Media\MediaFiles;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaRowNames;
use App\Services\Media\MediaStoreComparison;
use App\Services\Media\MediaStoreCopier;
use App\Support\Media\MediaQueue;
use App\Support\Settings\ProjectSettingsManager;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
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
    // An older one whose original is gone: nothing to rename there, and no reason to stop.
    $old = MediaAsset::factory()->create(['media_type' => MediaType::Video, 'disk' => 'public', 'path' => 'media/post-videos/old/master-0b0b0b0b0b0b.mp4', 'byte_size' => 5, 'metadata' => ['original_deleted_at' => '2026-12-01']]);
    Storage::disk('public')->put($old->path, 'video');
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
    // At once, though the site keeps nothing there yet: the media address may lead there already.
    expect($this->cloud->in('rg-media'))->toEqualCanonicalizing([$purged->path, $stays->path]);
    $purged->forceDelete();
    $this->travel(2)->hours();

    $this->artisan('media:copy-to', ['store' => 'r2', '--compare' => true])->expectsOutputToContain('1 the site has no more')->assertFailed();
    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Copied 1 files to Cloudflare R2; 0 would not go; 1 the site has no more were taken away.')->assertSuccessful();

    expect($this->cloud->in('rg-media'))->toBe([$stays->path])
        ->and($this->cloud->in('rg-private'))->toBe([$hidden->fresh()->path]);
});

it('takes away nothing when it would be too much', function () {
    connectR2($this->admin);

    foreach (range(1, 201) as $number) {
        $this->cloud->files["rg-media/media/post-images/{$number}.jpg"] = 'x';
    }

    $picture = uploadedPicture($this->admin);

    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('has 201 files the site has no more, too many to take away unasked')->assertFailed();
    // What is missing there comes all the same.
    expect($this->cloud->files)->toHaveCount(202)->toHaveKey("rg-media/{$picture->path}");

    $this->artisan('media:copy-to', ['store' => 'r2', '--take-away-all' => true])->assertSuccessful();
    expect($this->cloud->in('rg-media'))->toBe([$picture->path]);
});

it('takes nothing for left over that was stored within the hour: its row may be about to name it', function () {
    connectR2($this->admin);
    $this->cloud->files = ['rg-private/media/withdrawn/media/post-images/moving.jpg' => 'x', 'rg-private/media/withdrawn/media/post-images/left.jpg' => 'x'];
    $this->cloud->storedAt = ['rg-private/media/withdrawn/media/post-images/moving.jpg' => now()->subMinutes(50)->toIso8601ZuluString('millisecond')];

    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('1 the site has no more were taken away')->assertSuccessful();
    expect($this->cloud->in('rg-private'))->toBe(['media/withdrawn/media/post-images/moving.jpg']);

    $this->travel(11)->minutes();
    $this->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();
    expect($this->cloud->in('rg-private'))->toBe([]);
});

it('leaves no copy of a picture hidden or erased while it was being copied', function (string $what) {
    keepMediaAt(null);
    connectR2($this->admin);
    $picture = uploadedPicture($this->admin);
    Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    $this->cloud->onPut = function (string $key) use ($picture, $what): ?PromiseInterface {
        if ($key === "rg-media/{$picture->path}") {
            $what === 'hidden'
                ? app(MediaLifecycleService::class)->withdraw($picture)
                : app(MediaEraser::class)->finish(DB::transaction(fn () => app(MediaEraser::class)->record($picture, null)));
        }

        return null;
    };

    $this->artisan('media:copy-to', ['store' => 'r2']);

    expect($this->cloud->in('rg-media'))->toBe([]);
    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'purge_cache') && in_array("https://media.example.com/{$picture->path}", $request['files'], true));
})->with(['hidden', 'erased']);

/** The media address, answering from a store's open place. */
function mediaAddressLeadsTo(S3InMemory $cloud, string $bucket, array $headers = ['Access-Control-Allow-Origin' => '*']): void
{
    Http::fake(['media.example.com/*' => function (HttpRequest $request) use ($cloud, $bucket, $headers) {
        $file = $cloud->files[$bucket.parse_url($request->url(), PHP_URL_PATH)] ?? null;

        return Http::response($file ?? '', $file === null ? 404 : 200, $headers);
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
    'its pictures can’t be read by a page' => [function (TestCase $test): void {
        mediaAddressLeadsTo($test->cloud, 'rg-media', []);
        $test->artisan('media:copy-to', ['store' => 'r2']);
    }, 'doesn’t let the site’s pages read its pictures'],
    'it was connected anew meanwhile' => [function (TestCase $test): void {
        mediaAddressLeadsTo($test->cloud, 'rg-media');
        $test->artisan('media:copy-to', ['store' => 'r2']);
        $test->cloud->onPut = function (string $key): ?PromiseInterface {
            MediaStore::query()->increment('lock_version');

            return null;
        };
    }, 'Something was stored, connected or chosen meanwhile'],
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

/** R2 with every file of the site, the site keeping its media there from now on, and this server's copies left behind. */
function movedToR2(User $admin): void
{
    connectR2($admin);
    test()->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();
    app(MediaRowNames::class)->byStore();
    keepMediaAt(MediaStoreProvider::CloudflareR2);
}

it('closes and deletes the copy this server kept as well, once the site has moved', function (string $what) {
    $picture = uploadedPicture($this->admin);
    movedToR2($this->admin);
    $post = Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);
    expect(Storage::disk('public')->exists($picture->path))->toBeTrue();

    match ($what) {
        'hidden' => app(MediaLifecycleService::class)->withdraw($picture->fresh()),
        'erased' => app(MediaEraser::class)->finish(DB::transaction(fn () => app(MediaEraser::class)->record($picture->fresh(), null))),
        'purged' => $post->forceDelete() && $picture->fresh()->delete() && app(MediaLifecycleService::class)->purge($picture->fresh(), graceDays: 0),
    };

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($this->cloud->in('rg-media'))->toBe([])
        ->and($this->cloud->in('rg-private'))->toHaveCount($what === 'hidden' ? 1 : 0);
})->with(['hidden', 'erased', 'purged']);

it('loses no picture hidden before its copy came to the store', function () {
    movedToR2($this->admin);
    // Stored at this server by a request that began before the move, and named by the store's name.
    $picture = uploadedPicture($this->admin);
    $contents = $this->cloud->files["rg-media/{$picture->path}"];
    unset($this->cloud->files["rg-media/{$picture->path}"]);
    Storage::disk('public')->put($picture->path, $contents);
    $post = Post::factory()->create(['image_asset_id' => $picture->id, 'status' => PostStatus::Hidden]);

    expect(app(MediaLifecycleService::class)->withdraw($picture))->toBeTrue()
        ->and($this->cloud->files['rg-private/'.$picture->fresh()->path])->toBe($contents)
        ->and(Storage::disk('public')->exists($picture->path))->toBeFalse();

    $post->update(['status' => PostStatus::Published]);
    expect(app(MediaLifecycleService::class)->reinstate($picture))->toBeTrue()
        ->and($this->cloud->files["rg-media/{$picture->path}"])->toBe($contents);
});

it('brings what was stored at the store before, as often as asked, and closes what was hidden meanwhile', function () {
    [$hidden, $erased] = [uploadedPicture($this->admin), uploadedPicture($this->admin)];
    movedToR2($this->admin);
    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Name where to copy from with --from')->assertFailed();

    // A row that names this server still: its upload began before the move.
    keepMediaAt(null);
    $late = uploadedPicture($this->admin);
    expect($late->disk)->toBe('public');
    keepMediaAt(MediaStoreProvider::CloudflareR2);
    // Hidden and erased, and open again at the store: copied there a moment too late.
    Post::factory()->create(['image_asset_id' => $hidden->id, 'status' => PostStatus::Hidden]);
    app(MediaLifecycleService::class)->withdraw($hidden->fresh());
    app(MediaEraser::class)->finish(DB::transaction(fn () => app(MediaEraser::class)->record($erased->fresh(), null)));
    $this->cloud->files["rg-media/{$hidden->path}"] = $this->cloud->files["rg-media/{$erased->path}"] = 'open again';
    $this->travel(2)->minutes();

    $this->artisan('media:copy-to', ['store' => 'r2', '--from' => 'server'])->expectsOutputToContain('Copied 1 files to Cloudflare R2; 0 would not go; 2 the site has no more were taken away.')->assertSuccessful();

    expect($late->fresh()->disk)->toBe('media-public')
        ->and($this->cloud->in('rg-media'))->toBe([$late->path])
        ->and($this->cloud->in('rg-private'))->toBe([$hidden->fresh()->path])
        ->and(MediaErasure::query()->sole()->finished_at)->not->toBeNull();
});

it('leaves a row saved while it was copying under its old name until the next look', function () {
    movedToR2($this->admin);
    keepMediaAt(null);
    $late = uploadedPicture($this->admin);
    keepMediaAt(MediaStoreProvider::CloudflareR2);

    $this->artisan('media:copy-to', ['store' => 'r2', '--from' => 'server'])->assertSuccessful();
    expect($late->fresh()->disk)->toBe('public');

    $this->travel(2)->minutes();
    $this->artisan('media:copy-to', ['store' => 'r2', '--from' => 'server'])->assertSuccessful();
    expect($late->fresh()->disk)->toBe('media-public')
        ->and($this->cloud->in('rg-media'))->toBe([$late->path]);
});

it('takes away the open copy of a hidden picture however new it is', function () {
    connectR2($this->admin);
    $hidden = uploadedPicture($this->admin);
    Post::factory()->create(['image_asset_id' => $hidden->id, 'status' => PostStatus::Hidden]);
    app(MediaLifecycleService::class)->withdraw($hidden);
    $upload = 'rg-media/media/post-images/on-its-way.jpg';
    $this->cloud->files["rg-media/{$hidden->path}"] = $this->cloud->files[$upload] = 'open';
    $this->cloud->storedAt["rg-media/{$hidden->path}"] = $this->cloud->storedAt[$upload] = now()->toIso8601ZuluString('millisecond');

    $this->artisan('media:copy-to', ['store' => 'r2', '--compare' => true])->expectsOutputToContain('1 the site has no more')->assertFailed();
    $this->artisan('media:copy-to', ['store' => 'r2'])->assertSuccessful();

    expect(array_keys($this->cloud->files))->toEqualCanonicalizing([$upload, 'rg-private/'.$hidden->fresh()->path]);
});

it('closes a picture hidden while the store was taking it, though the store then failed to say so', function () {
    connectR2($this->admin);
    $picture = uploadedPicture($this->admin);
    $this->cloud->onPut = function (string $key) use ($picture): PromiseInterface {
        $this->cloud->onPut = null;
        $this->cloud->files[$key] = 'taken';
        MediaAsset::query()->whereKey($picture->id)->update(['disk' => 'local', 'path' => 'media/withdrawn/'.$picture->path]);

        return $this->cloud->refused(500, 'InternalError');
    };

    $this->artisan('media:copy-to', ['store' => 'r2'])->assertFailed();

    expect($this->cloud->in('rg-media'))->toBe([]);
});

it('counts no file of a failed video whose files are gone', function () {
    $video = MediaAsset::factory()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed, 'metadata' => ['original' => ['disk' => 'local', 'path' => 'media/originals/gone.mp4'], 'files_removed_at' => now()->toIso8601String()]]);
    expect(MediaFiles::count())->toBe(0);

    $video->update(['metadata' => ['original' => ['disk' => 'local', 'path' => 'media/originals/gone.mp4']]]);
    expect(MediaFiles::count())->toBeGreaterThan(0);
});

it('passes by any number of files that are gone, to the last one', function () {
    connectR2($this->admin);
    foreach (range(1, 12) as $number) {
        Storage::disk('public')->delete(uploadedPicture($this->admin)->path);
    }
    $last = uploadedPicture($this->admin);

    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Copied 1 files to Cloudflare R2; 12 would not go;')->assertFailed();
    expect($this->cloud->in('rg-media'))->toBe([$last->path]);
});

it('looks once more though the first look was given up', function () {
    uploadedPicture($this->admin);
    movedToR2($this->admin);
    $copy = StartMediaCopyAction::begin(MediaStoreProvider::Server, MediaStoreProvider::CloudflareR2, (int) $this->admin->id);
    MediaStoreCopy::query()->update(['finished_at' => null]);
    Queue::fake();

    (new CopyMediaToStoreJob($copy->id))->failed(new RuntimeException('Could not resolve host'));
    Queue::assertPushed(CopyMediaToStoreJob::class, fn (CopyMediaToStoreJob $job): bool => $job->isLastLook && $job->delay !== null);
    expect($copy->fresh()->isGoing())->toBeTrue()->and($copy->fresh()->problem)->toBe('Could not resolve host');

    (new CopyMediaToStoreJob($copy->id, isLastLook: true))->failed(new RuntimeException('Could not resolve host'));
    Queue::assertPushed(CopyMediaToStoreJob::class, 1);
    expect($copy->fresh()->finished_at)->not->toBeNull();
});

it('looks once more, after the longest job, for what came to the store before', function () {
    uploadedPicture($this->admin);
    movedToR2($this->admin);
    $copy = StartMediaCopyAction::begin(MediaStoreProvider::Server, MediaStoreProvider::CloudflareR2, (int) $this->admin->id);
    MediaStoreCopy::query()->update(['finished_at' => null]);
    Queue::fake();

    app()->call([new CopyMediaToStoreJob($copy->id), 'handle']);
    Queue::assertPushed(CopyMediaToStoreJob::class, fn (CopyMediaToStoreJob $job): bool => $job->isLastLook && now()->diffInMinutes($job->delay, true) > CopyMediaToStoreJob::LOOKS_AGAIN_AFTER_MINUTES - 1);
    expect($copy->fresh()->isGoing())->toBeTrue();
    $this->actingAs($this->admin);
    Livewire::test(MediaStores::class)->assertSee('Bringing what was stored at This server while the site was moving');

    // And however badly the first look went: nothing else brings what is there.
    Queue::fake();
    $this->cloud->isDown = true;
    expect(fn () => app()->call([new CopyMediaToStoreJob($copy->id), 'handle']))->toThrow(Exception::class);
    $this->cloud->isDown = false;
    Storage::disk('public')->deleteDirectory('media');
    unset($this->cloud->files[array_key_first($this->cloud->files)]);
    app()->call([new CopyMediaToStoreJob($copy->id), 'handle']);
    Queue::assertPushed(CopyMediaToStoreJob::class, 1);

    app()->call([new CopyMediaToStoreJob($copy->id, isLastLook: true), 'handle']);
    expect($copy->fresh()->finished_at)->not->toBeNull();
    Livewire::test(MediaStores::class)->assertSee('Copy the rest')->call('copyTo', 'r2')->assertDispatched('rg-admin-toast', tone: 'success');
    expect(MediaStoreCopy::latestTo(MediaStoreProvider::CloudflareR2)->source)->toBe(MediaStoreProvider::Server);
});

it('counts its time from the first file to go, and gets somewhere however little of it there is', function () {
    connectR2($this->admin);
    [uploadedPicture($this->admin), uploadedPicture($this->admin), uploadedPicture($this->admin)];
    $copier = app(MediaStoreCopier::class);

    foreach ([1, 2, 3] as $there) {
        $outcome = $copier->copy(MediaStoreProvider::Server, MediaStoreProvider::CloudflareR2, 0);
        expect($outcome->copied)->toBe(1)->and($this->cloud->in('rg-media'))->toHaveCount($there);
    }

    expect($outcome->finished)->toBeTrue();
});

it('copies no file shorter than its row says, though it knows no fingerprint', function () {
    connectR2($this->admin);
    $picture = uploadedPicture($this->admin);
    $picture->update(['checksum_sha256' => null]);
    Storage::disk('public')->put($picture->path, substr((string) Storage::disk('public')->get($picture->path), 0, 90));

    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('it is 90 bytes long')->assertFailed();
    expect($this->cloud->in('rg-media'))->toBe([]);
});

it('takes no store it does not know to copy from', function () {
    connectR2($this->admin);
    uploadedPicture($this->admin);

    $this->artisan('media:copy-to', ['store' => 'r2', '--from' => 'r22'])->expectsOutputToContain('No such store to copy from')->assertFailed();
    expect($this->cloud->in('rg-media'))->toBe([]);
});
