<?php

use App\Console\Commands\MediaRecordChecksumsCommand;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\MediaVariantName;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\User;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaVariantWriter;
use App\Services\Media\ProducedMediaFile;
use App\Support\Media\ImageUploadStorer;
use App\Support\Media\MediaAssetCreator;
use App\Support\Media\VideoUploadStorer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;

/*
 * The SHA-256 of every stored file, and of the upload it came from (docs/architecture/media.md, "Fingerprints"):
 * recorded as a file is stored, and by media:record-checksums for what was stored before.
 */

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
});

it('records what a picture was uploaded as and what it was stored as, which are not the same file', function () {
    $upload = UploadedFile::fake()->createWithContent('photo.jpg', jpegMarkerBytes(1200, 800));
    $source = hash_file('sha256', $upload->getRealPath());
    $user = User::factory()->create();

    $stored = app(ImageUploadStorer::class)->store($upload, MediaStoreRequest::forPostImage($user->id));
    $asset = app(MediaAssetCreator::class)->create($stored, MediaKind::PostImage, $user);

    expect($asset->refresh()->checksum_sha256)->toBe(hash('sha256', Storage::disk('public')->get($asset->path)))
        ->and($asset->source_sha256)->toBe($source)
        ->and($asset->source_sha256)->not->toBe($asset->checksum_sha256);

    // The same file again is known by what it was uploaded as.
    $again = app(ImageUploadStorer::class)->store(UploadedFile::fake()->createWithContent('again.jpg', jpegMarkerBytes(1200, 800)), MediaStoreRequest::forPostImage($user->id));
    expect($again->sourceSha256)->toBe($source)->and($again->path)->not->toBe($asset->path);
});

it('records a video’s original as both, since it is stored as it arrived', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    $user = User::factory()->create();
    $upload = fakeVideoUpload();
    $source = hash_file('sha256', $upload->getRealPath());

    $asset = app(MediaAssetCreator::class)->createProcessing(app(VideoUploadStorer::class)->store($upload, $user->id), $user);

    expect($asset->refresh())->checksum_sha256->toBe($source)->source_sha256->toBe($source)
        ->and(hash('sha256', Storage::disk('local')->get($asset->path)))->toBe($source);
});

it('gives each variant its own file’s, and a new one when the file is made again', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create(['path' => 'posts/2026/08/master.jpg']);
    $variant = app(MediaVariantWriter::class)->write($asset, jpegMarkerBytes(960, 640), variantSpec());
    $first = $variant->checksum_sha256;

    expect($first)->toBe(hash('sha256', Storage::disk('public')->get($variant->path)));

    $variant = app(MediaVariantWriter::class)->write($asset, solidCornerBlockJpeg(960, 640, 0, 0, 400, 400), variantSpec());

    expect($variant->checksum_sha256)->toBe(hash('sha256', Storage::disk('public')->get($variant->path)))->not->toBe($first);

    $file = tempnam(sys_get_temp_dir(), 'rendition-');
    file_put_contents($file, 'rendition-bytes');

    try {
        $rendition = app(MediaVariantWriter::class)->writeFile($asset, MediaVariantName::Video720, new ProducedMediaFile(localPath: $file, mimeType: 'video/mp4', extension: 'mp4', byteSize: 15, width: 1280, height: 720));
    } finally {
        @unlink($file);
    }

    expect($rendition->checksum_sha256)->toBe(hash('sha256', 'rendition-bytes'));
});

it('reads the fingerprints of the files stored before they were recorded, once each', function () {
    $old = createReadyPostAsset(path: 'media/post-images/old.jpg', masterBytes: 'an old picture');
    $deleted = createReadyPostAsset(path: 'media/post-images/deleted.jpg', masterBytes: 'a deleted one');
    $deleted->delete();
    $variant = MediaVariant::factory()->create(['media_asset_id' => $old->id, 'disk' => 'public', 'path' => 'media/post-images/old/640.webp']);
    Storage::disk('public')->put($variant->path, 'a smaller one');
    $recorded = createReadyPostAsset(path: 'media/post-images/recorded.jpg', masterBytes: 'whatever it is now');
    $recorded->update(['checksum_sha256' => str_repeat('a', 64)]);
    $gone = MediaAsset::factory()->postImage()->create(['path' => 'media/post-images/gone.jpg']);
    $processing = MediaAsset::factory()->create(['status' => MediaStatus::Processing, 'disk' => 'local', 'path' => 'media/originals/clip.mp4']);
    Storage::disk('local')->put($processing->path, 'about to be another file');
    $updated = $old->refresh()->updated_at;
    $this->travel(1)->days();

    $this->artisan('media:record-checksums', ['--niceness' => 0])
        ->expectsOutputToContain('Recorded 3 fingerprints; 1 files are not there, 0 could not be read.')
        ->assertSuccessful();

    expect($old->refresh()->checksum_sha256)->toBe(hash('sha256', 'an old picture'))
        ->and($old->source_sha256)->toBeNull()
        ->and($old->updated_at)->toEqual($updated)
        ->and($deleted->refresh()->checksum_sha256)->toBe(hash('sha256', 'a deleted one'))
        ->and($variant->refresh()->checksum_sha256)->toBe(hash('sha256', 'a smaller one'))
        ->and($recorded->refresh()->checksum_sha256)->toBe(str_repeat('a', 64))
        ->and($gone->refresh()->checksum_sha256)->toBeNull()
        ->and($processing->refresh()->checksum_sha256)->toBeNull();

    $this->artisan('media:record-checksums', ['--niceness' => 0])->expectsOutputToContain('Recorded 0 fingerprints')->assertSuccessful();
});

it('keeps the fingerprint a file stored over the one being read brought with it', function () {
    $asset = createReadyPostAsset(path: 'media/post-images/old.jpg', masterBytes: 'the old file');
    $real = app(MediaStorage::class);
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('exists')->andReturnTrue();
    $storage->shouldReceive('size')->andReturnUsing($real->size(...));
    $storage->shouldReceive('readStream')->andReturnUsing(function ($location) use ($real, $asset) {
        $stream = $real->readStream($location);
        MediaAsset::query()->whereKey($asset->id)->update(['checksum_sha256' => hash('sha256', 'the new file')]);

        return $stream;
    });
    app()->instance(MediaStorage::class, $storage);

    $this->artisan('media:record-checksums', ['--niceness' => 0])->expectsOutputToContain('Recorded 0 fingerprints')->assertSuccessful();

    expect($asset->refresh()->checksum_sha256)->toBe(hash('sha256', 'the new file'));
});

it('leaves the files of a picture being written or moved to the next run', function () {
    $asset = createReadyPostAsset(path: 'media/post-images/old.jpg', masterBytes: 'an old picture');
    $variant = MediaVariant::factory()->create(['media_asset_id' => $asset->id, 'disk' => 'public', 'path' => 'media/post-images/old/640.webp']);
    Storage::disk('public')->put($variant->path, 'a smaller one');
    $held = MediaLifecycleService::assetFilesLock($asset->id);
    $held->get();

    $this->artisan('media:record-checksums', ['--niceness' => 0])->expectsOutputToContain('Recorded 0 fingerprints; 0 files are not there, 0 could not be read.')->assertSuccessful();
    $held->release();
    $this->artisan('media:record-checksums', ['--niceness' => 0])->expectsOutputToContain('Recorded 2 fingerprints')->assertSuccessful();

    expect($variant->refresh()->checksum_sha256)->toBe(hash('sha256', 'a smaller one'))
        ->and($held->get())->toBeTrue();
});

it('goes on past a file it cannot read or reads only a part of, telling of the first', function () {
    Exceptions::fake();
    $broken = createReadyPostAsset(path: 'media/post-images/broken.jpg');
    $cut = createReadyPostAsset(path: 'media/post-images/cut.jpg', masterBytes: 'a picture cut off');
    $fine = createReadyPostAsset(path: 'media/post-images/fine.jpg', masterBytes: 'a fine picture');
    $real = app(MediaStorage::class);
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('exists')->andReturnTrue();
    $storage->shouldReceive('size')->andReturnUsing($real->size(...));
    $storage->shouldReceive('readStream')->andReturnUsing(fn ($location) => match ($location->path) {
        $broken->path => throw new RuntimeException('unreadable'),
        $cut->path => fopen('data://text/plain,a%20picture', 'rb'),
        default => $real->readStream($location),
    });
    app()->instance(MediaStorage::class, $storage);

    $this->artisan('media:record-checksums', ['--niceness' => 0])
        ->expectsOutputToContain('Recorded 1 fingerprints; 0 files are not there, 2 could not be read.')
        ->assertFailed();

    Exceptions::assertReportedCount(1);
    expect($fine->refresh()->checksum_sha256)->toBe(hash('sha256', 'a fine picture'))
        ->and($cut->refresh()->checksum_sha256)->toBeNull();
});

it('stops at a disk that does not answer, and at its time limit', function () {
    Exceptions::fake();
    foreach (range(1, 12) as $number) {
        createReadyPostAsset(path: "media/post-images/{$number}.jpg");
    }

    $this->artisan('media:record-checksums', ['--niceness' => 0, '--seconds' => 0])
        ->expectsOutputToContain('Recorded 0 fingerprints; 0 files are not there, 0 could not be read. Stopped at the time limit')
        ->assertSuccessful();

    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('exists')->times(10)->andThrow(new RuntimeException('no such disk'));
    app()->instance(MediaStorage::class, $storage);

    $this->artisan('media:record-checksums', ['--niceness' => 0])
        ->expectsOutputToContain('10 could not be read. Stopped: 10 files in a row')
        ->assertFailed();
    Exceptions::assertReportedCount(1);
});

it('never runs on both targets of one host at once', function () {
    expect(MediaRecordChecksumsCommand::at('staging'))->not->toBe(MediaRecordChecksumsCommand::at('production'));
});
