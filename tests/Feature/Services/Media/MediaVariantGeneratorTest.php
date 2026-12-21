<?php

use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Jobs\GenerateMediaVariantsJob;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\AvifEncoding;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\GeneratedMediaVariant;
use App\Services\Media\ImageVariantProcessor;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaVariantGenerator;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;
use App\Services\Media\MediaVariantWriter;
use App\Services\Media\NormalizedImage;
use App\Services\Media\StoredMedia;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
});

function storeMasterBytesFor(MediaAsset $asset, string $bytes): void
{
    Storage::disk($asset->disk)->put($asset->path, $bytes);
}

/**
 * A user stream wrapper whose stream_read() always throws — the only
 * reliable, deterministic way found to make a real stream_get_contents()
 * call fail on a genuinely open (fclose()-safe) resource: a plain closed
 * resource makes stream_get_contents() throw a TypeError instead (PHP 8.5),
 * and a wrapper that merely returns false from stream_read() is treated by
 * PHP's stream layer as a clean EOF (empty string), not a failure.
 */
final class FailingReadStreamWrapper
{
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        throw new RuntimeException('Simulated stream read failure.');
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function stream_close(): void {}
}

/**
 * Delegates every call to a real MediaStorage while counting readStream()
 * calls specifically — lets a test assert the master image was never even
 * opened, not just that the processor was never invoked (which alone
 * wouldn't catch a wasted read of an otherwise-unused master file).
 */
final class MasterStreamReadSpy implements MediaStorage
{
    public int $readStreamCalls = 0;

    public function __construct(private readonly MediaStorage $real) {}

    public function storeNormalized(NormalizedImage $image, MediaStoreRequest $request, ?string $originalFilename): StoredMedia
    {
        return $this->real->storeNormalized($image, $request, $originalFilename);
    }

    public function putContents(MediaLocation $location, string $contents, MediaVisibility $visibility): void
    {
        $this->real->putContents($location, $contents, $visibility);
    }

    public function putFile(MediaLocation $location, string $localPath, MediaVisibility $visibility): void
    {
        $this->real->putFile($location, $localPath, $visibility);
    }

    public function copyToFile(MediaLocation $location, string $localPath): void
    {
        $this->real->copyToFile($location, $localPath);
    }

    public function exists(MediaLocation $location): bool
    {
        return $this->real->exists($location);
    }

    public function size(MediaLocation $location): int
    {
        return $this->real->size($location);
    }

    public function readStream(MediaLocation $location)
    {
        $this->readStreamCalls++;

        return $this->real->readStream($location);
    }

    public function delete(MediaLocation $location): void
    {
        $this->real->delete($location);
    }

    public function deleteIfExists(MediaLocation $location): void
    {
        $this->real->deleteIfExists($location);
    }

    public function allFiles(string $disk, string $directory): array
    {
        return $this->real->allFiles($disk, $directory);
    }

    public function lastModified(MediaLocation $location): int
    {
        return $this->real->lastModified($location);
    }
}

it('generates every applicable variant, including open graph, for a post image asset', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, jpegMarkerBytes(2400, 1600));

    app(MediaVariantGenerator::class)->generateAll($asset);

    $names = $asset->variants()->get()->map(fn (MediaVariant $v) => $v->name->value)->sort()->values()->all();

    expect($names)->toBe(['open_graph', 'post_detail_1920', 'post_feed_1280', 'post_feed_640', 'post_feed_960']);

    $openGraph = $asset->variants()->where('name', MediaVariantName::OpenGraph->value)->firstOrFail();
    expect($openGraph->width)->toBe(1200)
        ->and($openGraph->height)->toBe(630)
        ->and($openGraph->mime_type)->toBe('image/jpeg');
});

it('makes a 960 WebP variant between the 640 and the 1280, capped at the feed sizes\' height', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    storeMasterBytesFor($asset, jpegMarkerBytes(2400, 1600));
    $tall = MediaAsset::factory()->postImage()->dimensions(800, 2400)->create(['path' => 'posts/2026/08/tall.jpg']);
    storeMasterBytesFor($tall, jpegMarkerBytes(800, 2400));

    app(MediaVariantGenerator::class)->generateAll($asset);
    app(MediaVariantGenerator::class)->generateAll($tall);

    $feed = $asset->variants()->where('name', MediaVariantName::PostFeed960)->firstOrFail();
    $capped = $tall->variants()->where('name', MediaVariantName::PostFeed960)->firstOrFail();

    expect([$feed->width, $feed->height, $feed->mime_type, $feed->extension])->toBe([960, 640, 'image/webp', 'webp'])
        // 1:3, its height reaches the 1600 cap first.
        ->and([$capped->width, $capped->height])->toBe([533, 1600]);
    Storage::disk('public')->assertExists($feed->path);
});

it('weighs an AVIF copy of each display variant where GD writes AVIF, and keeps each one as an AVIF as large as its WebP', function () {
    // Which copies beat their WebP is the codecs' to say, and differs between
    // builds: this checks that each was made and weighed, and what one kept
    // looks like. The weighing itself is told the sizes (MediaVariantWriterTest).
    withGdAvifEncoder();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    storeMasterBytesFor($asset, jpegMarkerBytes(2400, 1600));

    app(MediaVariantGenerator::class)->generateAll($asset);

    $variants = $asset->variants()->get()->keyBy(fn (MediaVariant $variant): string => $variant->name->value);
    $notKept = MediaVariantWriter::notKept($asset->fresh());

    foreach (['post_feed_640', 'post_feed_960', 'post_feed_1280', 'post_detail_1920'] as $name) {
        $copy = $variants->get("{$name}_avif");

        expect($copy !== null || in_array("{$name}_avif", $notKept, true))->toBeTrue("{$name}_avif was not weighed");

        if ($copy !== null) {
            expect([$copy->mime_type, $copy->extension])->toBe(['image/avif', 'avif'])
                ->and([$copy->width, $copy->height])->toBe([$variants[$name]->width, $variants[$name]->height]);
            Storage::disk('public')->assertExists($copy->path);
        }
    }

    // The share card stays a JPEG and has no copy.
    expect($variants['open_graph']->mime_type)->toBe('image/jpeg')
        ->and($variants->keys()->filter(fn (string $name): bool => str_starts_with($name, 'open_graph_'))->all())->toBe([])
        ->and(app(MediaVariantGenerator::class)->missing($asset->fresh()->load('variants')))->toBe([]);
});

it('makes no AVIF copy where GD cannot write AVIF, and counts none as missing', function () {
    $this->app->instance(AvifEncoding::class, new AvifEncoding(available: false));
    $processor = bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    storeMasterBytesFor($asset, 'master-bytes');

    app(MediaVariantGenerator::class)->generateAll($asset);

    expect($processor->invoked)->toBe(['post_feed_640', 'post_feed_960', 'post_feed_1280', 'post_detail_1920', 'open_graph'])
        ->and(app(MediaVariantGenerator::class)->missing($asset->fresh()))->toBe([]);
});

it('makes the AVIF copies after every WebP, weighing each against the WebP it copies', function () {
    withAvifCopies();
    $processor = bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    storeMasterBytesFor($asset, 'master-bytes');

    app(MediaVariantGenerator::class)->generateAll($asset);

    expect($processor->invoked)->toBe([
        'post_feed_640', 'post_feed_960', 'post_feed_1280', 'post_detail_1920', 'open_graph',
        'post_feed_640_avif', 'post_feed_960_avif', 'post_feed_1280_avif', 'post_detail_1920_avif',
    ])->and(MediaVariant::query()->count())->toBe(9);
});

it('counts a copy not kept, no smaller than its WebP, as made: weighed again only when forced', function () {
    withAvifCopies();
    $processor = bindRecordingImageVariantProcessor(null, MediaVariantName::PostFeed640Avif);
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    storeMasterBytesFor($asset, 'master-bytes');
    $generator = app(MediaVariantGenerator::class);

    $generator->generateAll($asset);

    expect(MediaVariant::query()->where('name', MediaVariantName::PostFeed640Avif)->exists())->toBeFalse()
        ->and(MediaVariant::query()->count())->toBe(8)
        ->and($generator->missing($asset->fresh()))->toBe([]);

    $processor->invoked = [];
    $generator->generateAll($asset->fresh());
    expect($processor->invoked)->toBe([]);

    $generator->generateAll($asset->fresh(), MediaVariantName::PostFeed640Avif, force: true);
    expect($processor->invoked)->toBe(['post_feed_640_avif']);
});

it('finishes an upload whose AVIF copy cannot be made: every WebP made, the job done, the copy recorded', function () {
    withAvifCopies();
    $processor = bindRecordingImageVariantProcessor(MediaVariantName::PostFeed640Avif);
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create(['path' => 'posts/2026/08/master.jpg']);
    storeMasterBytesFor($asset, 'master-bytes');

    app()->call([new GenerateMediaVariantsJob($asset->id), 'handle']);

    expect(MediaVariant::query()->where('mime_type', 'image/webp')->count())->toBe(4)
        ->and(MediaVariant::query()->where('mime_type', 'image/avif')->count())->toBe(3)
        ->and(MediaVariantWriter::notKept($asset->fresh()))->toBe(['post_feed_640_avif'])
        ->and(app(MediaVariantGenerator::class)->missing($asset->fresh()->load('variants')))->toBe([]);

    // Not tried again on every later run.
    $processor->invoked = [];
    app(MediaVariantGenerator::class)->generateAll($asset->fresh());
    expect($processor->invoked)->toBe([]);
});

it('only generates the requested variant when a filter is given', function () {
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, 'master-bytes');

    app(MediaVariantGenerator::class)->generateAll($asset, MediaVariantName::OpenGraph);

    $names = $asset->variants()->get()->map(fn (MediaVariant $v) => $v->name->value)->all();

    expect($names)->toBe(['open_graph']);
});

it('generates only the avatar variants that do not require an upscale', function () {
    // 100x100 source: avatar_128 (needs >=128) is skipped, avatar_256 too.
    $asset = MediaAsset::factory()->avatar()->dimensions(100, 100)->create([
        'path' => 'avatars/7/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, jpegMarkerBytes(100, 100));

    app(MediaVariantGenerator::class)->generateAll($asset);

    expect($asset->variants()->count())->toBe(0);
});

it('generates only the avatar variant that fits without upscaling', function () {
    // 200x200 source: avatar_128 fits, avatar_256 would require an upscale.
    $asset = MediaAsset::factory()->avatar()->dimensions(200, 200)->create([
        'path' => 'avatars/7/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, jpegMarkerBytes(200, 200));

    app(MediaVariantGenerator::class)->generateAll($asset);

    $names = $asset->variants()->get()->map(fn (MediaVariant $v) => $v->name->value)->all();

    expect($names)->toBe(['avatar_128']);
});

it('skips a soft-deleted asset', function () {
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    storeMasterBytesFor($asset, 'master-bytes');
    $asset->delete();

    expect($asset->trashed())->toBeTrue();

    app(MediaVariantGenerator::class)->generateAll($asset);

    expect(MediaVariant::query()->count())->toBe(0);
});

it('skips an asset that is not ready', function () {
    $asset = MediaAsset::factory()->postImage()->failed()->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);

    app(MediaVariantGenerator::class)->generateAll($asset);

    expect(MediaVariant::query()->count())->toBe(0);
});

it('skips a non-raster mime type such as svg', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(800, 600)->create([
        'path' => 'posts/2026/08/master.svg',
        'mime_type' => 'image/svg+xml',
    ]);

    app(MediaVariantGenerator::class)->generateAll($asset);

    expect(MediaVariant::query()->count())->toBe(0);
});

it('is idempotent: rerunning generateAll does not create duplicate rows', function () {
    bindRecordingImageVariantProcessor();
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
    ]);
    storeMasterBytesFor($asset, 'master-bytes');

    $generator = app(MediaVariantGenerator::class);
    $generator->generateAll($asset);
    $generator->generateAll($asset->fresh());

    expect(MediaVariant::query()->count())->toBe(5);
});

it('preserves already-succeeded variants and invokes generation only for the missing spec on retry', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, 'master-bytes');

    // Every spec succeeds except open_graph (registry order: it's last),
    // which fails on its first attempt only — exercising the task's own
    // "run 1: feed succeeds, OG fails; run 2: feed untouched, OG succeeds"
    // scenario without needing to mock the writer or the registry itself.
    // The processor also records every spec name it's actually asked to
    // generate, so the retry can be checked against invocation, not just
    // against row ids (same ids alone wouldn't prove the writer/processor
    // were skipped — MediaVariantWriter's updateOrCreate() would leave ids
    // unchanged even if every spec were blindly regenerated on retry).
    $trackingProcessor = bindRecordingImageVariantProcessor(failOnceFor: MediaVariantName::OpenGraph);
    $generator = app()->make(MediaVariantGenerator::class);

    expect(fn () => $generator->generateAll($asset))
        ->toThrow(RuntimeException::class, 'Simulated open_graph generation failure.');

    expect($trackingProcessor->invoked)->toBe(['post_feed_640', 'post_feed_960', 'post_feed_1280', 'post_detail_1920', 'open_graph']);

    $afterFirstRun = MediaVariant::query()->pluck('id', 'name')->all();
    // Row iteration order isn't guaranteed across database engines without
    // an explicit ORDER BY, so the set of names is compared unordered.
    expect(collect(array_keys($afterFirstRun))->sort()->values()->all())
        ->toBe(['post_detail_1920', 'post_feed_1280', 'post_feed_640', 'post_feed_960'])
        ->and(MediaVariant::query()->where('name', MediaVariantName::OpenGraph->value)->exists())->toBeFalse();

    $trackingProcessor->invoked = [];

    // Second run, same tracking processor (no longer throwing for OG):
    // already-succeeded specs must not even be passed to the processor —
    // not merely "left with unchanged ids" — and the missing open_graph
    // variant is filled in.
    app()->make(MediaVariantGenerator::class)->generateAll($asset->fresh());

    expect($trackingProcessor->invoked)->toBe(['open_graph']);

    $afterSecondRun = MediaVariant::query()->pluck('id', 'name')->all();
    expect($afterSecondRun['post_feed_640'])->toBe($afterFirstRun['post_feed_640'])
        ->and($afterSecondRun['post_feed_960'])->toBe($afterFirstRun['post_feed_960'])
        ->and($afterSecondRun['post_feed_1280'])->toBe($afterFirstRun['post_feed_1280'])
        ->and($afterSecondRun['post_detail_1920'])->toBe($afterFirstRun['post_detail_1920'])
        ->and($afterSecondRun)->toHaveKey('open_graph');
});

it('does not invoke the processor or open the master stream at all when every applicable spec is already generated', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, 'master-bytes');

    $processor = bindRecordingImageVariantProcessor();
    app(MediaVariantGenerator::class)->generateAll($asset);
    $processor->invoked = [];

    // Not merely "the processor was never called" — the master file must
    // never even be opened when nothing needs it, which the skip check
    // alone doesn't prove: readMasterBytes() used to run unconditionally
    // before the per-spec skip check, wasting a full storage read on every
    // no-op recovery run.
    $readStreamSpy = new MasterStreamReadSpy(app(MediaStorage::class));
    $this->app->instance(MediaStorage::class, $readStreamSpy);

    app()->make(MediaVariantGenerator::class)->generateAll($asset->fresh());

    expect($processor->invoked)->toBe([])
        ->and($readStreamSpy->readStreamCalls)->toBe(0);
});

it('regenerates every applicable spec when force is true, even though nothing is missing', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    storeMasterBytesFor($asset, 'master-bytes');

    $processor = bindRecordingImageVariantProcessor();
    app(MediaVariantGenerator::class)->generateAll($asset);
    $beforeForce = MediaVariant::query()->pluck('id', 'name')->all();
    $processor->invoked = [];

    app()->make(MediaVariantGenerator::class)->generateAll($asset->fresh(), force: true);

    // force: true bypasses the skip-if-already-generated check entirely —
    // every applicable spec is genuinely re-invoked, not merely left alone
    // (which would produce the exact same ids/count too, so that alone
    // wouldn't prove force did anything).
    expect(collect($processor->invoked)->sort()->values()->all())
        ->toBe(['open_graph', 'post_detail_1920', 'post_feed_1280', 'post_feed_640', 'post_feed_960']);

    $afterForce = MediaVariant::query()->pluck('id', 'name')->all();
    expect(MediaVariant::query()->count())->toBe(5)
        ->and($afterForce)->toBe($beforeForce);
});

it('logs and rethrows when the master image bytes cannot be read', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/missing-master.jpg',
    ]);
    // Deliberately not writing any bytes at this path.

    Log::shouldReceive('error')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'MediaVariantGenerator: master image missing or unreadable.'
            && $context['media_asset_id'] === $asset->id
            && is_string($context['exception_class']));

    expect(fn () => app(MediaVariantGenerator::class)->generateAll($asset))
        ->toThrow(MediaStorageException::class);

    expect(MediaVariant::query()->count())->toBe(0);
});

it('logs and rethrows when the master stream opens successfully but a read from it fails', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/unreadable-master.jpg',
    ]);

    if (! in_array('failing-read-stream', stream_get_wrappers(), true)) {
        stream_wrapper_register('failing-read-stream', FailingReadStreamWrapper::class);
    }
    $resource = fopen('failing-read-stream://x', 'r');

    $mediaStorage = Mockery::mock(MediaStorage::class);
    $mediaStorage->shouldReceive('readStream')->once()->andReturn($resource);

    $generator = new MediaVariantGenerator(
        app(MediaVariantSpecificationRegistry::class),
        app(MediaVariantWriter::class),
        $mediaStorage,
    );

    Log::shouldReceive('error')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'MediaVariantGenerator: master image missing or unreadable.'
            && $context['media_asset_id'] === $asset->id
            && $context['exception_class'] === RuntimeException::class);

    expect(fn () => $generator->generateAll($asset))
        ->toThrow(RuntimeException::class, 'Simulated stream read failure.');

    expect(MediaVariant::query()->count())->toBe(0);
});

it('logs a failure with the variant name and asset id, without leaking image bytes, and rethrows', function () {
    $asset = MediaAsset::factory()->postImage()->dimensions(2400, 1600)->create([
        'path' => 'posts/2026/08/master.jpg',
        'mime_type' => 'image/jpeg',
    ]);
    // Text, not a JPEG: the failing processor never decodes the master,
    // and unlike raw JPEG bytes (on which json_encode() returns false),
    // text survives the json_encode() below, so a leak into the log
    // context would actually trip the checks.
    storeMasterBytesFor($asset, str_repeat('master-bytes', 100));

    $failingProcessor = new class implements ImageVariantProcessor
    {
        public function generate(string $masterBytes, string $mimeType, MediaVariantSpecification $specification): GeneratedMediaVariant
        {
            throw new RuntimeException('Simulated processor failure.');
        }
    };
    $this->app->instance(ImageVariantProcessor::class, $failingProcessor);

    Log::shouldReceive('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($asset): bool {
            $json = json_encode($context);

            return $message === 'MediaVariantGenerator: variant generation failed.'
                && $context['media_asset_id'] === $asset->id
                && $context['variant'] === MediaVariantName::PostFeed640->value
                && $context['exception_class'] === RuntimeException::class
                && ! str_contains($json, 'master-bytes')
                && strlen($json) < 500; // no serialized image bytes hiding in the context
        });

    expect(fn () => app()->make(MediaVariantGenerator::class)->generateAll($asset))->toThrow(RuntimeException::class);
});
