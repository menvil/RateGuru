<?php

use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\ProjectSettings;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaOrphanScanner;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    // The orphan scan reads the private disk's originals too: never this machine's real files.
    Storage::fake('local');
});

/**
 * MediaOrphanScanner reads a physical file's *real* filesystem mtime
 * (MediaStorage::lastModified()) — Storage::fake() writes to a real local
 * temp directory, so Carbon::setTestNow() has no effect on it. Rather than
 * time-travel, these tests drive the age boundary through
 * orphan_grace_hours itself: 0 makes any just-written file immediately
 * "old enough" (its real mtime is always <= the real "now" the cutoff is
 * computed from); a large value keeps a just-written file well within
 * grace, deterministically, regardless of the real wall-clock time the
 * test happens to run at.
 */
it('does not flag a file that has a matching MediaAsset row', function () {
    config(['media.lifecycle.orphan_grace_hours' => 0]);
    $asset = MediaAsset::factory()->postImage()->create(['path' => 'media/post-images/known.jpg']);
    Storage::disk('public')->put($asset->path, 'bytes');

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toBeEmpty();
});

it('knows a hidden file by its row on a site whose public and closed files share one disk', function () {
    config(['media.lifecycle.orphan_grace_hours' => 0, 'media.disks.public' => 'local']);
    ProjectSettings::factory()->create(['media_store' => 'server']);
    $asset = MediaAsset::factory()->postImage()->create(['disk' => 'media-private', 'path' => 'media/withdrawn/media/post-images/hidden.jpg']);
    Storage::disk('local')->put($asset->path, 'bytes');
    Storage::disk('local')->put('media/withdrawn/media/post-images/left.jpg', 'bytes');

    expect(array_column(app(MediaOrphanScanner::class)->scan(), 'path'))->toBe(['media/withdrawn/media/post-images/left.jpg']);
});

it('does not flag a file that has a matching MediaVariant row', function () {
    config(['media.lifecycle.orphan_grace_hours' => 0]);
    $asset = MediaAsset::factory()->postImage()->create(['path' => 'media/post-images/master.jpg']);
    $variant = MediaVariant::factory()->create([
        'media_asset_id' => $asset->id,
        'disk' => 'public',
        'path' => 'media/post-images/master/variant.jpg',
    ]);
    Storage::disk('public')->put($asset->path, 'master-bytes');
    Storage::disk('public')->put($variant->path, 'variant-bytes');

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toBeEmpty();
});

it('does not flag a file still owned by an asset that is soft-deleted but within its purge grace period', function () {
    config(['media.lifecycle.orphan_grace_hours' => 0]);
    $asset = MediaAsset::factory()->postImage()->create(['path' => 'media/post-images/graced.jpg']);
    Storage::disk('public')->put($asset->path, 'bytes');
    $asset->delete();

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toBeEmpty();
});

it('does not flag a file that has no matching row but is not old enough yet', function () {
    config(['media.lifecycle.orphan_grace_hours' => 24]);
    Storage::disk('public')->put('media/post-images/fresh-orphan.jpg', 'bytes');

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toBeEmpty();
});

it('flags a file that has no matching row once it clears the orphan grace period', function () {
    config(['media.lifecycle.orphan_grace_hours' => 0]);
    Storage::disk('public')->put('media/post-images/old-orphan.jpg', 'bytes');

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toHaveCount(1)
        ->and($orphans[0]->disk)->toBe('public')
        ->and($orphans[0]->path)->toBe('media/post-images/old-orphan.jpg');
});

it('only scans configured media directories, not the whole disk', function () {
    config(['media.lifecycle.orphan_grace_hours' => 0]);
    Storage::disk('public')->put('unrelated/other-app-file.txt', 'bytes');

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toBeEmpty();
});

it('does not misclassify any known file as an orphan once the known-locations scan crosses a chunk boundary', function () {
    // knownLocations() chunks in pages of 500 — chunk()'s offset-based
    // pagination can silently skip rows under concurrent writes, which
    // chunkById()'s cursor-based pagination doesn't. This dataset is sized
    // to exceed one page, so a regression back to chunk() (or a broken
    // cursor column) would show up as spurious orphans here even without
    // any concurrent writes, since a chunking bug that drops the "last row
    // of a page" boundary would reproduce deterministically.
    config(['media.lifecycle.orphan_grace_hours' => 0]);

    $assets = MediaAsset::factory()->postImage()->count(510)
        ->sequence(fn ($sequence) => ['path' => "media/post-images/known-{$sequence->index}.jpg"])
        ->create();

    foreach ($assets as $asset) {
        Storage::disk('public')->put($asset->path, 'bytes');
    }

    $orphans = app(MediaOrphanScanner::class)->scan();

    expect($orphans)->toBeEmpty();
});

it('passes over a file deleted between the listing and its time being read, and lets any other failure through', function (bool $stillThere) {
    $location = new MediaLocation((string) config('media.disks.public'), 'media/post-images/gone.jpg');
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('allFiles')->andReturnUsing(fn (string $disk, string $directory): array => $directory === 'media/post-images' ? [$location->path] : []);
    $storage->shouldReceive('lastModified')->andThrow(MediaStorageException::notFound($location->disk, $location->path));
    $storage->shouldReceive('exists')->andReturn($stillThere);
    $scanner = new MediaOrphanScanner($storage, app(MediaDisks::class));

    if ($stillThere) {
        expect(fn () => $scanner->scan())->toThrow(MediaStorageException::class);
    } else {
        expect($scanner->scan())->toBe([]);
    }
})->with(['gone since the listing' => [false], 'still there' => [true]]);
