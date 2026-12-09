<?php

use App\Enums\MediaTool;
use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Support\StudioAi\StudioAnalysisFrameReader;
use App\Support\StudioAi\StudioAnalysisImageReader;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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
        ->and($first)->toContain('-protocol_whitelist', '-format_whitelist', 'mjpeg')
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
    $this->freezeTime();
    $runner = bindFrameTakingFfmpeg(millisecondsEach: 2000);

    $frames = app(StudioAnalysisFrameReader::class)->read(storedClip(['duration_ms' => 90_000]));

    expect(StudioAnalysisFrameReader::BUDGET_SECONDS)->toBe(5)
        ->and(array_column($runner->calls, 'timeout'))->toBe([5, 3, 1])
        ->and($frames)->toHaveCount(3);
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
