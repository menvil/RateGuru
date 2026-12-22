<?php

use App\Enums\MediaStatus;
use App\Enums\MediaStoreProvider;
use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaVariant;
use App\Models\User;
use App\Services\Media\MediaRowNames;
use App\Services\Media\MediaStoreComparison;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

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
        ->expectsOutputToContain('Copied 5 files to Cloudflare R2; 0 would not go.')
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
        ->expectsOutputToContain('Copied 1 files to Cloudflare R2; 2 would not go.')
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
    $this->artisan('media:copy-to', ['store' => 'r2'])->expectsOutputToContain('Copied 0 files to Cloudflare R2; 10 would not go. Stopped before the last one')->assertFailed();

    $this->artisan('media:copy-to', ['store' => 'nowhere'])->expectsOutputToContain('No such store')->assertFailed();
});

it('asks for no file a row has none of', function () {
    connectR2($this->admin);
    MediaAsset::factory()->create(['status' => MediaStatus::Failed, 'media_type' => MediaType::Video, 'metadata' => ['files_removed_at' => now()->toIso8601String()]]);
    MediaAsset::factory()->create(['status' => MediaStatus::Processing, 'media_type' => MediaType::Video, 'metadata' => ['import' => ['url' => 'https://example.test/v']]]);

    expect(app(MediaStoreComparison::class)->with(MediaStoreProvider::CloudflareR2)->files)->toBe(0);
});
