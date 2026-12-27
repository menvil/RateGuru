<?php

use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\GdImageVariantProcessor;
use App\Services\Media\ImageVariantProcessor;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaRemover;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaVariantPathGenerator;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantWriter;
use App\Services\Media\ProducedMediaFile;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Storage::fake('public');
});

it('writes the variant file and row for a first-time generation', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();

    $variant = app(MediaVariantWriter::class)->write($asset, $bytes, $spec);

    expect($variant->media_asset_id)->toBe($asset->id)
        ->and($variant->name)->toBe(MediaVariantName::PostFeed640)
        ->and($variant->path)->toMatch('#^posts/2026/08/master/post_feed_640-[0-9a-f]{12}\.jpg$#')
        ->and($variant->width)->toBe(640)
        ->and($variant->height)->toBe(427);

    Storage::disk('public')->assertExists($variant->path);
    expect(MediaVariant::query()->count())->toBe(1);
});

it('is idempotent across repeated writes for the same asset and spec', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();
    $writer = app(MediaVariantWriter::class);

    $first = $writer->write($asset, $bytes, $spec);
    $second = $writer->write($asset, $bytes, $spec);

    expect(MediaVariant::query()->count())->toBe(1)
        ->and($second->id)->toBe($first->id)
        ->and($second->path)->toBe($first->path);
});

it('deletes the just-written file when the database upsert fails on a first-time write', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();
    $exception = null;

    MediaVariant::saving(function (): void {
        throw new RuntimeException('Simulated first-time DB failure.');
    });

    try {
        app(MediaVariantWriter::class)->write($asset, $bytes, $spec);
    } catch (RuntimeException $caught) {
        $exception = $caught;
    } finally {
        MediaVariant::flushEventListeners();
    }

    expect($exception?->getMessage())->toBe('Simulated first-time DB failure.')
        ->and(MediaVariant::query()->count())->toBe(0);

    expect(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([]);
});

it('keeps the file made again the same when the database upsert fails', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();
    $writer = app(MediaVariantWriter::class);

    $expectedPath = $writer->write($asset, $bytes, $spec)->path;
    Storage::disk('public')->assertExists($expectedPath);

    $exception = null;

    MediaVariant::saving(function (): void {
        throw new RuntimeException('Simulated regeneration DB failure.');
    });

    try {
        $writer->write($asset, $bytes, $spec);
    } catch (RuntimeException $caught) {
        $exception = $caught;
    } finally {
        MediaVariant::flushEventListeners();
    }

    expect($exception?->getMessage())->toBe('Simulated regeneration DB failure.');
    // Written to where it was before the failing upsert, and the row still
    // names it: deleting it would leave nothing at all.
    Storage::disk('public')->assertExists($expectedPath);
    expect(MediaVariant::query()->count())->toBe(1)
        // Unknown until all of it is there again.
        ->and(MediaVariant::query()->sole()->checksum_sha256)->toBeNull();
});

it('gives a variant made different another address, and deletes its previous file', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create(['path' => 'posts/2026/08/master.jpg']);
    $writer = app(MediaVariantWriter::class);

    $first = $writer->write($asset, jpegMarkerBytes(960, 640), variantSpec())->path;
    $again = $writer->write($asset, solidCornerBlockJpeg(960, 640, 0, 0, 400, 400), variantSpec());

    expect($again->path)->not->toBe($first)
        ->and(MediaVariant::query()->sole()->path)->toBe($again->path)
        ->and(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([$again->path]);
});

it('moves a variant regenerated in another format and deletes its previous file', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $writer = app(MediaVariantWriter::class);

    $writer->write($asset, $bytes, variantSpec());
    $moved = $writer->write($asset, $bytes, variantSpec(outputMimeType: 'image/webp'));

    expect($moved->path)->toMatch('#^posts/2026/08/master/post_feed_640-[0-9a-f]{12}\.webp$#')
        ->and($moved->mime_type)->toBe('image/webp')
        ->and(MediaVariant::query()->count())->toBe(1);
    expect(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([$moved->path]);
});

it('keeps the previous file and deletes the new one when moving a variant fails in the database', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $writer = app(MediaVariantWriter::class);
    $kept = $writer->write($asset, $bytes, variantSpec())->path;
    $exception = null;

    MediaVariant::saving(function (): void {
        throw new RuntimeException('Simulated move DB failure.');
    });

    try {
        $writer->write($asset, $bytes, variantSpec(outputMimeType: 'image/webp'));
    } catch (RuntimeException $caught) {
        $exception = $caught;
    } finally {
        MediaVariant::flushEventListeners();
    }

    // The row still names the previous file, so that one must survive.
    expect($exception?->getMessage())->toBe('Simulated move DB failure.')
        ->and(MediaVariant::query()->sole()->path)->toBe($kept)
        ->and(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([$kept]);
});

it('reports a cleanup failure but still propagates the original database exception', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();

    $mediaStorage = Mockery::mock(MediaStorage::class);
    $mediaStorage->shouldReceive('putContents')->once();
    $mediaStorage->shouldReceive('delete')->once()->andThrow(new RuntimeException('Simulated cleanup failure.'));

    $writer = new MediaVariantWriter(new GdImageVariantProcessor, new MediaVariantPathGenerator, $mediaStorage, app(MediaDisks::class), app(MediaRemover::class));

    Exceptions::fake();
    $exception = null;

    MediaVariant::saving(function (): void {
        throw new RuntimeException('Simulated first-time DB failure.');
    });

    try {
        $writer->write($asset, $bytes, $spec);
    } catch (RuntimeException $caught) {
        $exception = $caught;
    } finally {
        MediaVariant::flushEventListeners();
    }

    // The propagated exception is the original DB failure, not the cleanup
    // failure — the two share a class, so the message is what pins it down.
    expect($exception?->getMessage())->toBe('Simulated first-time DB failure.');

    Exceptions::assertReported(
        fn (RuntimeException $reported): bool => $reported->getMessage() === 'Simulated cleanup failure.',
    );
});

/**
 * PHP has no safe way to interleave two writers within a single process
 * (forking a process with an open PDO connection is unsafe, and
 * RefreshDatabase's per-test transaction isn't visible to a genuinely
 * separate process anyway), so a real two-process race isn't exercised
 * here. Instead, this drives the actual synchronization primitive
 * write() uses (a `database`-store lock under the same key) from the
 * outside: hold the lock externally, prove write() can't proceed past it —
 * not even far enough to touch disk — then release it and prove write()
 * completes normally. That's the concrete guarantee a concurrent writer
 * relies on.
 */
it('serializes the whole write lifecycle behind a lock keyed by asset and variant name', function () {
    config(['media.variant_lock.wait_seconds' => 1]);
    // Lock::block() retries every 250 ms until wait_seconds has passed on
    // Carbon's clock. Faking the sleep and advancing Carbon with it runs the
    // same retries without the real second of waiting; a plain Sleep::fake()
    // would leave Carbon behind and spin on the lock for that second instead.
    Sleep::fake(syncWithCarbon: true);

    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();

    // Must be the same store write() itself locks against (Cache::lock(),
    // the default store, is a different backend entirely in this app's
    // config — acquiring a lock there wouldn't contend with write() at all).
    $externalLock = Cache::store('database')->lock("media-variant-write:{$asset->id}:{$spec->name->value}", 10);
    expect($externalLock->get())->toBeTrue();

    try {
        $exception = null;

        // A failed lock-acquire attempt under the `database` store means a
        // failed unique-key INSERT — under PostgreSQL specifically, that
        // marks the *whole* current transaction as aborted, not just that
        // one statement (a Postgres-only behavior; the same code is fine on
        // MySQL/SQLite). Running the attempt inside its own nested
        // DB::transaction() turns that into a savepoint: when the resulting
        // exception unwinds out of the closure, Laravel issues ROLLBACK TO
        // SAVEPOINT for us, which clears the aborted state so the rest of
        // this test (still inside RefreshDatabase's own wrapping
        // transaction) can keep issuing queries normally afterward.
        try {
            DB::transaction(function () use ($asset, $bytes, $spec): void {
                app(MediaVariantWriter::class)->write($asset, $bytes, $spec);
            });
        } catch (Throwable $caught) {
            $exception = $caught;
        }

        expect($exception)->not->toBeNull();

        // The lock covers the file write too, not just the DB upsert — a
        // writer that couldn't acquire it must not have touched disk at all.
        expect(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([])
            ->and(MediaVariant::query()->count())->toBe(0);
    } finally {
        $externalLock->release();
    }

    $variant = app(MediaVariantWriter::class)->write($asset, $bytes, $spec);

    Storage::disk('public')->assertExists($variant->path);
});

it('does not delete the file when another row already claims its exact disk and path', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(960, 640)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    $bytes = jpegMarkerBytes(960, 640);
    $spec = variantSpec();
    $expectedPath = app(MediaVariantPathGenerator::class)->generate($asset, $spec->name, 'jpg', hash('sha256', app(ImageVariantProcessor::class)->generate($bytes, $asset->mime_type, $spec)->bytes));

    // Simulates the outcome a concurrent writer's successful commit would
    // leave behind, without needing an actual second process: some other
    // MediaVariant row already exists at the exact (disk, path) this
    // first-time write is about to produce.
    $otherAsset = MediaAsset::factory()->postImage()->create();
    MediaVariant::factory()->named(MediaVariantName::PostFeed640)->create([
        'media_asset_id' => $otherAsset->id,
        'disk' => 'public',
        'path' => $expectedPath,
    ]);

    $exception = null;

    MediaVariant::saving(function (MediaVariant $variant) use ($asset): void {
        if ((int) $variant->media_asset_id === $asset->id) {
            throw new RuntimeException('Simulated first-time DB failure.');
        }
    });

    try {
        app(MediaVariantWriter::class)->write($asset, $bytes, $spec);
    } catch (RuntimeException $caught) {
        $exception = $caught;
    } finally {
        MediaVariant::flushEventListeners();
    }

    expect($exception?->getMessage())->toBe('Simulated first-time DB failure.');
    // Deleting here would have destroyed the other row's file — the claimed
    // check must have skipped it.
    Storage::disk('public')->assertExists($expectedPath);
});

it('stores a file a tool produced as a variant, at the derived path, with its length', function () {
    $asset = MediaAsset::factory()->create([
        'disk' => 'public',
        'path' => 'media/post-videos/2026/11/clip.mp4',
        'mime_type' => 'video/mp4',
        'extension' => 'mp4',
    ]);
    $file = tempnam(sys_get_temp_dir(), 'rendition-');
    file_put_contents($file, 'rendition-bytes');

    try {
        $variant = app(MediaVariantWriter::class)->writeFile($asset, MediaVariantName::Video720, new ProducedMediaFile(
            localPath: $file,
            mimeType: 'video/mp4',
            extension: 'mp4',
            byteSize: 15,
            width: 1280,
            height: 720,
            durationMs: 14_960,
        ));
    } finally {
        @unlink($file);
    }

    expect($variant->path)->toBe('media/post-videos/2026/11/clip/video_720-'.substr(hash('sha256', 'rendition-bytes'), 0, 12).'.mp4')
        ->and([$variant->width, $variant->height, $variant->duration_ms, $variant->mime_type])->toBe([1280, 720, 14_960, 'video/mp4'])
        ->and(Storage::disk('public')->get($variant->path))->toBe('rendition-bytes');
});

/** An AVIF copy of the 960 feed size, weighed against its WebP. */
function feed960AvifCopy(): MediaVariantSpecification
{
    return variantSpec(MediaVariantName::PostFeed960Avif, 960, 1600, quality: 52, outputMimeType: 'image/avif', alternativeOf: MediaVariantName::PostFeed960);
}

it('writes an AVIF variant GD encodes beside the master, as an .avif of the size asked', function () {
    // Format and geometry only: whether a copy beats its WebP is the codecs'
    // to say, so the weighing below is told the sizes instead.
    withGdAvifEncoder();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);

    $avif = app(MediaVariantWriter::class)->write($asset, jpegMarkerBytes(2400, 1600), variantSpec(MediaVariantName::PostFeed960Avif, 960, 1600, quality: 52, outputMimeType: 'image/avif'));

    expect([$avif->mime_type, $avif->extension])->toBe(['image/avif', 'avif'])
        ->and($avif->path)->toMatch('#^posts/2026/08/master/post_feed_960_avif-[0-9a-f]{12}\.avif$#')
        ->and([$avif->width, $avif->height])->toBe([960, 640])
        ->and($avif->byte_size)->toBe(strlen(Storage::disk('public')->get($avif->path)));
});

it('keeps an AVIF copy that comes out smaller than the WebP it copies, beside it', function () {
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    $writer = app(MediaVariantWriter::class);

    $webp = $writer->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    $avif = $writer->write($asset, 'master', feed960AvifCopy());

    expect($avif)->not->toBeNull()
        ->and($avif->mime_type)->toBe('image/avif')
        ->and($avif->path)->toMatch('#^posts/2026/08/master/post_feed_960_avif-[0-9a-f]{12}\.avif$#')
        ->and($avif->byte_size)->toBeLessThan($webp->byte_size)
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe([]);
    Storage::disk('public')->assertExists($avif->path);
});

it('keeps no AVIF copy that comes out no smaller than its WebP, and marks it weighed', function () {
    bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed960Avif);
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    $writer = app(MediaVariantWriter::class);

    $writer->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));

    expect($writer->write($asset, 'master', feed960AvifCopy()))->toBeNull()
        ->and($asset->variants()->get()->map(fn (MediaVariant $variant): string => $variant->name->value)->all())->toBe(['post_feed_960'])
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe(['post_feed_960_avif']);
    expect(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([$asset->variants()->sole()->path]);
});

it('removes a copy kept before once a regeneration makes it no smaller, and keeps the other keys of the metadata', function () {
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'metadata' => ['import' => ['url' => 'https://example.test/photo']],
    ]);
    app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    $kept = app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy());
    Storage::disk('public')->assertExists($kept->path);

    bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed960Avif);
    $again = app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy());

    expect($again)->toBeNull()
        ->and(MediaVariant::query()->where('name', MediaVariantName::PostFeed960Avif)->exists())->toBeFalse()
        ->and($asset->fresh()->metadata)->toBe(['import' => ['url' => 'https://example.test/photo'], MediaVariantWriter::NOT_KEPT => ['post_feed_960_avif']]);
    Storage::disk('public')->assertMissing($kept->path);
});

it('keeps a copy kept before, row and all, when its file will not go as a regeneration drops it', function () {
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    $kept = app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy());

    // The storage refuses to delete that one file.
    app()->instance(MediaStorage::class, new SelectiveDeleteFailureStorage(app(MediaStorage::class), $kept->path));

    bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed960Avif);
    app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy());

    // Its row stays for a withdrawal to find, the file is still there, and nothing marks it not kept.
    expect(MediaVariant::query()->whereKey($kept->id)->exists())->toBeTrue()
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe([]);
    Storage::disk('public')->assertExists($kept->path);
});

it('clears the mark of a copy once a regeneration keeps it', function () {
    bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed960Avif);
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy());
    expect(MediaVariantWriter::notKept($asset->fresh()))->toBe(['post_feed_960_avif']);

    bindRecordingImageVariantProcessor();
    $kept = app(MediaVariantWriter::class)->write($asset->fresh(), 'master', feed960AvifCopy());

    expect($kept?->name)->toBe(MediaVariantName::PostFeed960Avif)
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe([])
        ->and($asset->fresh()->metadata)->toBeEmpty();
});

it('makes no copy before the variant it copies, and leaves it unmarked for when that variant is made', function () {
    $processor = bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);

    expect(app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy()))->toBeNull()
        ->and($processor->invoked)->toBe([])
        ->and(MediaVariant::query()->count())->toBe(0)
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe([]);
});

it('writes a variant where the asset is now, not where the copy the caller loaded says it was', function () {
    Storage::fake('local');
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    $loaded = $asset->fresh();
    // A moderator withdraws the picture while its variants are being made.
    $asset->forceFill(['disk' => 'local', 'path' => 'media/withdrawn/posts/2026/08/master.jpg', 'visibility' => MediaVisibility::Private])->save();

    $variant = app(MediaVariantWriter::class)->write($loaded, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));

    expect($variant->disk)->toBe('local')
        ->and($variant->path)->toMatch('#^media/withdrawn/posts/2026/08/master/post_feed_960-[0-9a-f]{12}\.webp$#')
        ->and(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([]);
    Storage::disk('local')->assertExists($variant->path);
});

it('keeps an upload\'s WebP when its AVIF copy cannot be made, recording the copy as not kept', function () {
    $processor = bindRecordingImageVariantProcessor(MediaVariantName::PostFeed960Avif);
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    Log::spy();

    expect(app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy()))->toBeNull()
        ->and($processor->invoked)->toBe(['post_feed_960', 'post_feed_960_avif'])
        ->and($asset->variants()->get()->map(fn (MediaVariant $variant): string => $variant->name->value)->all())->toBe(['post_feed_960'])
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe(['post_feed_960_avif']);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'could not be made')
        && $context['media_asset_id'] === $asset->id && $context['variant'] === 'post_feed_960_avif');
});

it('still fails a WebP variant the processor cannot make', function () {
    bindRecordingImageVariantProcessor(MediaVariantName::PostFeed960);
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);

    expect(fn () => app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp')))
        ->toThrow(RuntimeException::class, 'Simulated post_feed_960 generation failure.');
});

it('lets no withdrawal run between reading where the asset is and writing its variant there', function () {
    Storage::fake('local');
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    Storage::disk('public')->put($asset->path, 'master');
    $media = app(MediaLifecycleService::class);
    [$asked, $withdrawn] = [false, null];
    // A moderator's withdrawal, arriving after the writer read the asset's
    // place and wrote the file, just before the row names it.
    MediaVariant::saving(function () use ($media, $asset, &$asked, &$withdrawn): void {
        if (! $asked) {
            $asked = true;
            $withdrawn = $media->withdraw($asset);
        }
    });

    try {
        $variant = app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    } finally {
        MediaVariant::flushEventListeners();
    }

    // Held off — its job tries again — so the variant is where the asset is.
    expect($withdrawn)->toBeFalse()
        ->and($variant->disk)->toBe($asset->fresh()->disk);

    expect($media->withdraw($asset))->toBeTrue()
        ->and($asset->fresh()->disk)->toBe('local')
        ->and($variant->fresh()->disk)->toBe('local');
    expect(Storage::disk('public')->allFiles('posts/2026/08/master'))->toBe([]);
});

/**
 * Whether the variant's write lock was held each time the asset's metadata
 * was written during $write — a probe of the lock, let go at once if won.
 *
 * @return list<bool>
 */
function variantLockHeldWhileMarking(MediaAsset $asset, MediaVariantName $name, Closure $write): array
{
    $held = [];
    $probing = false;

    DB::listen(function (QueryExecuted $query) use ($asset, $name, &$held, &$probing): void {
        $sql = strtolower($query->sql);

        if ($probing || ! str_starts_with($sql, 'update') || ! str_contains($sql, 'media_assets') || ! str_contains($sql, 'metadata')) {
            return;
        }

        $probing = true;
        $probe = Cache::store('database')->lock("media-variant-write:{$asset->id}:{$name->value}", 5);
        $won = $probe->get();

        if ($won) {
            $probe->release();
        }

        $held[] = ! $won;
        $probing = false;
    });

    $write();

    return $held;
}

it('marks a copy not kept, and clears the mark of one kept, while it holds the copy\'s write lock', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed960Avif);
    app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));

    $marking = variantLockHeldWhileMarking($asset, MediaVariantName::PostFeed960Avif, fn () => app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy()));
    bindRecordingImageVariantProcessor();
    $clearing = variantLockHeldWhileMarking($asset, MediaVariantName::PostFeed960Avif, fn () => app(MediaVariantWriter::class)->write($asset->fresh(), 'master', feed960AvifCopy()));

    expect($marking)->toBe([true])
        ->and($clearing)->toBe([true])
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe([]);
});

it('clears the mark of a copy it keeps though the asset it was handed was loaded before the mark', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed960Avif);
    app(MediaVariantWriter::class)->write($asset, 'master', variantSpec(MediaVariantName::PostFeed960, 960, 1600, outputMimeType: 'image/webp'));
    $loadedBefore = $asset->fresh();
    // Another run weighs the copy, and does not keep it.
    app(MediaVariantWriter::class)->write($asset, 'master', feed960AvifCopy());
    expect(MediaVariantWriter::notKept($asset->fresh()))->toBe(['post_feed_960_avif']);

    bindRecordingImageVariantProcessor();
    $kept = app(MediaVariantWriter::class)->write($loadedBefore, 'master', feed960AvifCopy());

    expect($kept)->not->toBeNull()
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe([]);
});
