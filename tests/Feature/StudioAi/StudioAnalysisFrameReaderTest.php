<?php

use App\Enums\MediaStatus;
use App\Enums\MediaTool;
use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Enums\StudioImageAnalysisError;
use App\Models\MediaAsset;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\Exceptions\MediaToolInterruptedException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Services\Media\FfmpegInput;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\MediaToolResult;
use App\Services\Media\MediaToolRunner;
use App\Services\Media\NormalizedImage;
use App\Services\Media\StoredMedia;
use App\Support\StudioAi\StudioAnalysisFrameReader;
use App\Support\StudioAi\StudioAnalysisImageReader;
use App\Support\StudioAi\StudioClock;
use App\Support\StudioAi\StudioImageAnalysisFailedException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * What the post's request is shown of a video or animated GIF: four to six
 * frames spread over its length, past its first and last twentieth, taken by
 * the one ffmpeg run that takes a classifier's frames, at the feed's size and
 * within an image's byte limit, inside a time budget of their own — and its
 * poster, with a warning, when too few can be taken. Nothing it writes
 * outlasts the read. RATEGURU_REAL_FFMPEG=1 also takes them from a real clip.
 */
beforeEach(function () {
    Storage::fake('public');
});

afterEach(function () {
    if (isset($this->dir)) {
        exec('rm -rf '.escapeshellarg($this->dir));
    }
});

/**
 * The media storage as it is, but for a stream that takes $seconds on $clock
 * to start arriving — and, when given, is $stream in place of the file's.
 *
 * @param  resource|null  $stream
 */
function slowToReadStorage(MediaStorage $real, StudioClock $clock, float $seconds, mixed $stream = null): MediaStorage
{
    return new class($real, $clock, $seconds, $stream) implements MediaStorage
    {
        public function __construct(private MediaStorage $real, private StudioClock $clock, private float $seconds, private mixed $stream) {}

        public function readStream(MediaLocation $location)
        {
            $this->clock->advance($this->seconds);

            return $this->stream ?? $this->real->readStream($location);
        }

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
    };
}

/** A stored clip's asset: a 24-second video with sound unless told otherwise. */
function storedClip(array $attributes = []): MediaAsset
{
    return MediaAsset::query()->findOrFail(studioPlanWithStoredVideo($attributes)->image_asset_id);
}

it('spreads four to six frames from a twentieth of the way in to as far from the end, more for a longer clip', function () {
    expect(StudioAnalysisFrameReader::times(3_000))->toBe([150, 1050, 1950, 2850])
        ->and(StudioAnalysisFrameReader::times(20_000))->toHaveCount(4)
        ->and(StudioAnalysisFrameReader::times(24_000))->toBe([1200, 6600, 12000, 17400, 22800])
        ->and(StudioAnalysisFrameReader::times(30_000))->toHaveCount(6)
        ->and(StudioAnalysisFrameReader::times(90_000))->toBe([4500, 20700, 36900, 53100, 69300, 85500]);
});

it('takes each frame from the master by the classifier\'s frame run: a JPEG no larger than the feed, through the input whitelists', function () {
    $runner = bindFrameTakingFfmpeg();

    $frames = app(StudioAnalysisFrameReader::class)->read(storedClip());

    expect($frames)->toHaveCount(5)
        ->and($frames[0]->mimeType)->toBe('image/jpeg')
        ->and([$frames[0]->width, $frames[0]->height])->toBe([64, 36])
        ->and(array_map(fn (array $call): string => $call['arguments'][array_search('-ss', $call['arguments'], true) + 1], $runner->calls))
        ->toBe(['1.200', '6.600', '12.000', '17.400', '22.800']);

    $first = $runner->calls[0]['arguments'];
    expect($runner->calls[0]['tool'])->toBe(MediaTool::Ffmpeg)
        ->and($first[array_search('-protocol_whitelist', $first, true) + 1])->toBe('file')
        ->and($first[array_search('-format_whitelist', $first, true) + 1])->toBe(implode(',', FfmpegInput::DEMUXERS))
        ->and($first[array_search('-i', $first, true) + 1])->toStartWith('file:')
        ->and($first)->toContain('mjpeg')
        ->and($first[array_search('-vf', $first, true) + 1])->toBe("scale='min(1280,iw)':'min(1280,ih)':force_original_aspect_ratio=decrease");
});

it('leaves out a frame ffmpeg cannot take, and one larger than an image may be', function () {
    bindFrameTakingFfmpeg(failing: [1]);

    expect(app(StudioAnalysisFrameReader::class)->read(storedClip()))->toHaveCount(4);

    bindFrameTakingFfmpeg();
    config(['content_studio.image_analysis.max_image_bytes' => 100]);

    expect(app(StudioAnalysisFrameReader::class)->read(storedClip()))->toBe([]);
});

it('keeps within its budget: each run bounded by what is left of it, none started with less than a second', function () {
    $clock = stopStudioClock();
    $runner = bindFrameTakingFfmpeg(millisecondsEach: 2000, clock: $clock);

    $frames = app(StudioAnalysisFrameReader::class)->read(storedClip(['duration_ms' => 90_000]));

    // Two seconds a frame: the third run has one second left, and is stopped at it.
    expect(StudioAnalysisFrameReader::BUDGET_SECONDS)->toBe(5)
        ->and(array_column($runner->calls, 'timeout'))->toBe([5, 3, 1])
        ->and($frames)->toHaveCount(2)
        ->and($clock->seconds())->toBe(5.0);
});

it('copies the master whole, a piece at a time, for the frame runs to read', function () {
    $asset = storedClip();
    $master = random_bytes(StudioAnalysisFrameReader::COPY_CHUNK_BYTES * 2 + 123);
    Storage::disk('public')->put($asset->path, $master);
    $copies = [];
    bindRecordingMediaToolRunner([function (array $arguments) use (&$copies) {
        $copies[] = file_get_contents(Str::after($arguments[array_search('-i', $arguments, true) + 1], 'file:'));
        file_put_contents((string) end($arguments), jpegMarkerBytes());

        return new MediaToolResult(0, '', '');
    }]);

    app(StudioAnalysisFrameReader::class)->read($asset);

    expect($copies)->toHaveCount(1)
        ->and($copies[0] === $master)->toBeTrue();
});

it('gives up a copy of the master still going when the budget runs out, running no ffmpeg', function () {
    $clock = stopStudioClock();
    $runner = bindFrameTakingFfmpeg();
    $asset = storedClip();
    // The master takes six seconds to start arriving, as a slow disk might.
    app()->instance(MediaStorage::class, slowToReadStorage(app(MediaStorage::class), $clock, 6.0));

    expect(app(StudioAnalysisFrameReader::class)->read($asset))->toBe([])
        ->and($runner->calls)->toBe([]);
});

it('waits for a master that stops arriving no longer than the budget has left, where its stream takes a timeout', function () {
    $clock = stopStudioClock();
    $runner = bindFrameTakingFfmpeg();
    $asset = storedClip();
    // A socket nothing is ever written to, opened with a fifth of a second of the budget left.
    [$reading, $writing] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    app()->instance(MediaStorage::class, slowToReadStorage(app(MediaStorage::class), $clock, StudioAnalysisFrameReader::BUDGET_SECONDS - 0.2, $reading));
    $started = hrtime(true);

    expect(app(StudioAnalysisFrameReader::class)->read($asset))->toBe([])
        ->and($runner->calls)->toBe([])
        ->and((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.15)->toBeLessThan(2.0);

    fclose($writing);
});

it('counts a frame the same as the one before it once: a clip of few frames a second gives one frame for two moments', function () {
    $writes = fn (int $width): Closure => function (array $arguments) use ($width) {
        file_put_contents((string) end($arguments), jpegMarkerBytes($width, 36));

        return new MediaToolResult(0, '', '');
    };
    bindRecordingMediaToolRunner([$writes(64), $writes(64), $writes(65), $writes(65), $writes(66)]);

    $frames = app(StudioAnalysisFrameReader::class)->read(storedClip());

    expect(array_map(fn ($frame): ?int => $frame->width, $frames))->toBe([64, 65, 66]);
});

it('leaves out a frame whose run a signal stopped, and takes the rest', function () {
    $runner = bindFrameTakingFfmpeg();
    $calls = 0;
    app()->instance(MediaToolRunner::class, new class($runner, $calls) implements MediaToolRunner
    {
        public function __construct(private RecordingMediaToolRunner $runner, private int $calls) {}

        public function run(MediaTool $tool, array $arguments, int $timeoutSeconds): MediaToolResult
        {
            if (++$this->calls === 2) {
                throw MediaToolInterruptedException::bySignal(MediaTool::Ffmpeg);
            }

            return $this->runner->run($tool, $arguments, $timeoutSeconds);
        }
    });

    expect(app(StudioAnalysisFrameReader::class)->read(storedClip()))->toHaveCount(4);
});

it('removes every file it wrote, however the read ends', function (Closure $arrange) {
    $runner = $arrange();

    try {
        app(StudioAnalysisFrameReader::class)->read(storedClip());
    } catch (Throwable) {
        // What fails is the caller's to fall back from; the files are gone either way.
    }

    expect($runner->calls)->not->toBeEmpty();

    foreach (framePathsAskedOf($runner) as $path) {
        expect(file_exists($path))->toBeFalse()
            ->and(is_dir(dirname($path)))->toBeFalse();
    }
})->with([
    'frames taken' => [fn () => bindFrameTakingFfmpeg()],
    'some failing' => [fn () => bindFrameTakingFfmpeg(failing: [0, 2])],
    'ffmpeg gone part way' => [fn () => bindRecordingMediaToolRunner([
        function (array $arguments) {
            file_put_contents((string) end($arguments), jpegMarkerBytes());

            throw MediaToolUnavailableException::cannotStart(MediaTool::Ffmpeg);
        },
    ])],
]);

it('shows a photo as its one picture, and a video or GIF as its frames, saying what the clip is', function (MediaType $type, array $clip, string $line) {
    bindFrameTakingFfmpeg();
    $photo = studioPlanWithStoredPhoto();

    $still = app(StudioAnalysisImageReader::class)->media($photo->image_asset_id);

    expect($still->images)->toHaveCount(1)
        ->and($still->isClip())->toBeFalse()
        ->and($still->data())->toBeNull()
        ->and($still->framesLine())->toBeNull();

    $media = app(StudioAnalysisImageReader::class)->media(storedClip(['media_type' => $type, 'has_audio' => $type === MediaType::Video])->id);

    expect($media->images)->toHaveCount(5)
        ->and($media->isClip())->toBeTrue()
        ->and($media->data())->toBe($clip)
        ->and($media->framesLine())->toBe($line);
})->with([
    'a video' => [MediaType::Video, ['kind' => 'video', 'seconds' => 24, 'frames' => 5, 'sound' => true], 'The next 5 images are frames of one 24-second video, in the order they play.'],
    'a GIF' => [MediaType::Animation, ['kind' => 'gif', 'seconds' => 24, 'frames' => 5, 'sound' => false], 'The next 5 images are frames of one 24-second animated GIF, in the order they play.'],
]);

it('takes no frames of a video or GIF processing has not made Ready, reading it as a photo is, which finds nothing to send', function (MediaStatus $status) {
    $runner = bindFrameTakingFfmpeg();
    // Its asset points at the original as it arrived; no poster is made yet.
    $asset = storedClip(['status' => $status]);
    $asset->variants()->delete();

    expect(fn () => app(StudioAnalysisImageReader::class)->media($asset->id))
        ->toThrow(fn (StudioImageAnalysisFailedException $exception) => expect($exception->error)->toBe(StudioImageAnalysisError::ImageUnavailable))
        ->and($runner->calls)->toBe([]);
})->with([MediaStatus::Processing, MediaStatus::Failed]);

it('shows the poster, as a photo is shown, and logs a warning, when too few frames can be taken', function (Closure $arrange, int $taken, ?string $exception) {
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });
    $asset = storedClip();
    $arrange($asset);

    $media = app(StudioAnalysisImageReader::class)->media($asset->id);

    $poster = $asset->variants()->sole();
    $warning = collect($logged)->firstWhere('message', 'studio.image_analysis.frames_unavailable');
    expect($media->isClip())->toBeFalse()
        ->and($media->images)->toHaveCount(1)
        ->and($media->images[0]->bytes)->toBe(Storage::disk('public')->get($poster->path))
        ->and($warning['level'])->toBe('warning')
        ->and($warning['context'])->toMatchArray(['media_asset_id' => $asset->id, 'media_type' => 'video', 'frames_taken' => $taken, 'exception_class' => $exception]);
})->with([
    'every frame failing' => [fn () => bindFrameTakingFfmpeg(failing: range(0, 7)), 0, null],
    'one frame taken' => [fn () => bindFrameTakingFfmpeg(failing: [0, 1, 2, 3]), 1, null],
    'one frame, the same each time' => [fn () => bindRecordingMediaToolRunner(array_fill(0, 5, function (array $arguments) {
        file_put_contents((string) end($arguments), jpegMarkerBytes(64, 36));

        return new MediaToolResult(0, '', '');
    })), 1, null],
    'ffmpeg missing' => [fn () => bindRecordingMediaToolRunner([fn () => throw MediaToolUnavailableException::cannotStart(MediaTool::Ffmpeg)]), 0, MediaToolUnavailableException::class],
    'the master gone' => [fn (MediaAsset $asset) => [bindFrameTakingFfmpeg(), Storage::disk('public')->delete($asset->path)], 0, MediaStorageException::class],
    'no length known' => [fn (MediaAsset $asset) => [bindFrameTakingFfmpeg(), $asset->forceFill(['duration_ms' => null])->save()], 0, null],
]);

it('takes real frames from a real clip, at the feed\'s size, well inside its budget', function () {
    $this->dir = requireRealFfmpeg();
    $asset = storedClip(['duration_ms' => 12_000]);
    makeWithRealFfmpeg(['-f', 'lavfi', '-i', 'testsrc2=duration=12:size=1080x1920:rate=10', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-force_key_frames', 'expr:gte(t,n_forced*2)', $this->dir.'/master.mp4']);
    Storage::disk('public')->put($asset->path, (string) file_get_contents($this->dir.'/master.mp4'));
    $started = hrtime(true);

    $frames = app(StudioAnalysisFrameReader::class)->read($asset);

    expect($frames)->toHaveCount(4)
        ->and(array_map(fn ($frame): array => [$frame->mimeType, $frame->width, $frame->height], $frames))->each->toBe(['image/jpeg', 720, 1280])
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(StudioAnalysisFrameReader::BUDGET_SECONDS);
});
