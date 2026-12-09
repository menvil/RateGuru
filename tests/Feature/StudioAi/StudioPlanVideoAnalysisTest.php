<?php

use App\Actions\Posts\FinalizePostMediaAction;
use App\Actions\Studio\AnalyseReadyStudioMediaAction;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\StudioImageAnalysisError;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanStatus;
use App\Enums\StudioPostTextGenerationStatus;
use App\Jobs\ProcessVideoAssetJob;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\StudioPlanTextGeneration;
use App\Models\User;
use App\Support\StudioAi\OpenAiStudioPostWriter;
use App\Support\StudioAi\StudioImageDescription;
use Database\Factories\StudioPlanImageAnalysisFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A Content Studio draft's video is analysed once the media queue has made it
 * Ready — never sooner, since only processing makes its master and poster —
 * as the administrator who gave it, of every draft still holding it. The
 * post's request is shown its frames, in the order they play, with what the
 * clip is; its poster when they cannot be taken; nothing of one not Ready;
 * and it keeps to the job's time, on one clock, whatever the frames took.
 */

beforeEach(function () {
    Queue::fake();
    Storage::fake('public');
    Http::preventStrayRequests();
    configureStudioImageAnalysis();
});

/** The answer of a clip's request: the factory's, with what moves. */
function studioClipAnswerBody(): array
{
    return studioImageDescriptionBody(['viewer_notes' => StudioPlanImageAnalysisFactory::viewerNotes(['motion' => 'she turns slowly towards the camera and laughs'])]);
}

/** Runs the post's job for the plan, as the editor or the media queue asks for it. */
function analyseStudioPlanMedia(StudioPlan $plan): StudioPlanImageAnalysis
{
    $analysis = requestStudioImageAnalysis(User::factory()->admin()->create(), $plan);
    runStudioImageAnalysisJob($analysis);

    return $analysis->refresh();
}

/** The widths of the images a request carried, in its order: the faked frames are each one wider. */
function imageWidthsSent(HttpClientRequest $request): array
{
    $images = array_values(array_filter($request->data()['input'][0]['content'], fn (array $part): bool => $part['type'] === 'input_image'));

    return array_map(fn (array $part): int => getimagesizefromstring(base64_decode(Str::after($part['image_url'], 'base64,')))[0], $images);
}

/** A draft holding a video of its administrator's, at the given status. */
function studioDraftWithVideo(MediaStatus $status, array $plan = []): array
{
    $admin = User::factory()->admin()->create();
    $video = MediaAsset::factory()->postImage()->create(['owner_user_id' => $admin->id, 'media_type' => MediaType::Video, 'status' => $status]);

    return [StudioPlan::factory()->create(['image_asset_id' => $video->id, ...$plan]), $video, $admin];
}

it('asks for the analysis of a draft\'s video once the media queue has made it Ready', function () {
    [$plan, $video] = studioDraftWithVideo(MediaStatus::Ready);
    bindRecordingMediaToolRunner();

    // Ready already, as an earlier run left it: the processor skips it, and the job still settles it.
    app()->call([new ProcessVideoAssetJob($video->id), 'handle']);

    $analysis = StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->sole();

    expect($analysis->status)->toBe(StudioImageAnalysisStatus::Queued)
        ->and($analysis->source_image_asset_id)->toBe($video->id);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('asks for it also when the video is made Ready by the job\'s last attempt or the sweep, which finalize it alone', function () {
    [$plan, $video] = studioDraftWithVideo(MediaStatus::Ready);

    app(FinalizePostMediaAction::class)->ready($video);

    expect(StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->sole()->source_image_asset_id)->toBe($video->id);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('asks for no second analysis when the job settles the same video again', function () {
    [$plan, $video] = studioDraftWithVideo(MediaStatus::Ready);

    app(AnalyseReadyStudioMediaAction::class)->handle($video);
    app(AnalyseReadyStudioMediaAction::class)->handle($video);

    expect(StudioPlanImageAnalysis::query()->where('studio_plan_id', $plan->id)->count())->toBe(1);
    Queue::assertPushed(AnalyzeStudioPlanImageJob::class, 1);
});

it('asks for nothing for a draft that moved on, a video no draft holds, or with analysis not configured', function (Closure $arrange) {
    [$plan, $video] = studioDraftWithVideo(MediaStatus::Ready);
    $arrange($plan, $video);

    app(AnalyseReadyStudioMediaAction::class)->handle($video->fresh());

    expect(StudioPlanImageAnalysis::query()->exists())->toBeFalse();
    Queue::assertNotPushed(AnalyzeStudioPlanImageJob::class);
})->with([
    'an approved draft' => [fn (StudioPlan $plan) => $plan->forceFill(['status' => StudioPlanStatus::Approved])->save()],
    'a video replaced on the draft' => [fn (StudioPlan $plan) => $plan->forceFill(['image_asset_id' => null])->save()],
    'analysis not configured' => [fn () => configureStudioImageAnalysis(['enabled' => false])],
    'an owner who no longer manages plans' => [fn (StudioPlan $plan, MediaAsset $video) => User::query()->whereKey($video->owner_user_id)->update(['role' => 'user'])],
]);

it('never lets a failure here keep the video from being Ready', function () {
    [, $video] = studioDraftWithVideo(MediaStatus::Ready);
    // The analysis's own write fails, as a lost database connection would.
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'studio_plan_image_analyses')) {
            throw new RuntimeException('database went away');
        }
    });
    Exceptions::fake();

    app(AnalyseReadyStudioMediaAction::class)->handle($video);

    expect($video->fresh()->status)->toBe(MediaStatus::Ready);
    Exceptions::assertReported(RuntimeException::class);
});

it('shows the post\'s request a video\'s frames in the order they play, after a line saying what they are, with the clip as data', function () {
    $runner = bindFrameTakingFfmpeg();
    Http::fake(['api.openai.com/*' => Http::response(studioClipAnswerBody())]);
    $plan = studioPlanWithStoredVideo(['duration_ms' => 24_000, 'has_audio' => true]);

    $analysis = analyseStudioPlanMedia($plan);

    Http::assertSentCount(1);
    Http::assertSent(function (HttpClientRequest $request): bool {
        $body = $request->data();
        $content = $body['input'][0]['content'];

        expect(array_column($content, 'type'))->toBe(['input_text', 'input_text', 'input_image', 'input_image', 'input_image', 'input_image', 'input_image'])
            ->and($content[1]['text'])->toBe('The next 5 images are frames of one 24-second video, in the order they play.')
            ->and(imageWidthsSent($request))->toBe([64, 65, 66, 67, 68])
            ->and(studioRequestData($request)['media'])->toBe(['kind' => 'video', 'seconds' => 24, 'frames' => 5, 'sound' => true])
            ->and(array_key_first(studioRequestData($request)))->toBe('media')
            ->and($body['text']['format']['schema']['properties']['analysis']['properties']['viewer_notes']['required'])->toContain('motion')
            ->and($body['instructions'])->toContain(OpenAiStudioPostWriter::MOTION_NOTE.'.')->toContain(OpenAiStudioPostWriter::CLIP_NOTE."\n");

        return true;
    });

    // Taken in the order they play, a twentieth of the way in to as far from the end.
    expect(array_map(fn (array $call): string => $call['arguments'][array_search('-ss', $call['arguments'], true) + 1], $runner->calls))->toBe(['1.200', '6.600', '12.000', '17.400', '22.800'])
        ->and($analysis->status)->toBe(StudioImageAnalysisStatus::Completed)
        ->and(StudioImageDescription::from($analysis->result)->motion())->toBe('she turns slowly towards the camera and laughs')
        ->and(StudioPlanTextGeneration::query()->sole()->status)->toBe(StudioPostTextGenerationStatus::Completed);
});

it('shows an animated GIF as its frames too, saying it is one, with no sound', function () {
    bindFrameTakingFfmpeg();
    Http::fake(['api.openai.com/*' => Http::response(studioClipAnswerBody())]);

    analyseStudioPlanMedia(studioPlanWithStoredVideo(['media_type' => MediaType::Animation, 'has_audio' => false, 'duration_ms' => 3_000]));

    Http::assertSent(function (HttpClientRequest $request): bool {
        expect($request->data()['input'][0]['content'][1]['text'])->toBe('The next 4 images are frames of one 3-second animated GIF, in the order they play.')
            ->and(imageWidthsSent($request))->toBe([64, 65, 66, 67])
            ->and(studioRequestData($request)['media'])->toBe(['kind' => 'gif', 'seconds' => 3, 'frames' => 4, 'sound' => false]);

        return true;
    });
});

it('still shows a photo as its one picture, asking nothing of motion and running no ffmpeg', function () {
    $runner = bindFrameTakingFfmpeg();
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);

    analyseStudioPlanMedia(studioPlanWithStoredPhoto());

    Http::assertSent(function (HttpClientRequest $request): bool {
        $body = $request->data();

        expect(array_column($body['input'][0]['content'], 'type'))->toBe(['input_text', 'input_image'])
            ->and(studioRequestData($request))->not->toHaveKey('media')
            ->and($body['text']['format']['schema']['properties']['analysis']['properties']['viewer_notes']['properties'])->not->toHaveKey('motion')
            ->and($body['instructions'])->not->toContain(OpenAiStudioPostWriter::MOTION_NOTE)->not->toContain(OpenAiStudioPostWriter::CLIP_NOTE)
            ->and($body['instructions'])->toContain('in_scene: the things around her that stand out.')
            ->and($body['instructions'])->toContain("open the same way.\n- Clean text only");

        return true;
    });
    expect($runner->calls)->toBe([]);
});

it('falls back to the poster, as a photo is shown, with a logged warning, when the frames cannot be taken', function () {
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });
    bindFrameTakingFfmpeg(failing: range(0, 7));
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);
    $plan = studioPlanWithStoredVideo();
    $poster = MediaAsset::query()->findOrFail($plan->image_asset_id)->variants()->sole();

    $analysis = analyseStudioPlanMedia($plan);

    Http::assertSent(function (HttpClientRequest $request) use ($poster): bool {
        $content = $request->data()['input'][0]['content'];

        expect(array_column($content, 'type'))->toBe(['input_text', 'input_image'])
            ->and($content[1]['image_url'])->toBe('data:image/jpeg;base64,'.base64_encode(Storage::disk('public')->get($poster->path)))
            ->and(studioRequestData($request))->not->toHaveKey('media');

        return true;
    });
    $warning = collect($logged)->firstWhere('message', 'studio.image_analysis.frames_unavailable');
    expect($analysis->status)->toBe(StudioImageAnalysisStatus::Completed)
        ->and($warning['level'])->toBe('warning')
        ->and($warning['context'])->toMatchArray(['media_asset_id' => $plan->image_asset_id, 'media_type' => 'video', 'frames_taken' => 0, 'exception_class' => null]);
});

it('leaves none of the files the frames were taken into, whatever the request then does', function (Closure $response) {
    $runner = bindFrameTakingFfmpeg();
    Http::fake(['api.openai.com/*' => $response]);

    analyseStudioPlanMedia(studioPlanWithStoredVideo());

    expect(framePathsAskedOf($runner))->toHaveCount(5);

    foreach (framePathsAskedOf($runner) as $path) {
        expect(file_exists($path))->toBeFalse()
            ->and(is_dir(dirname($path)))->toBeFalse();
    }
})->with([
    'answered' => [fn () => Http::response(studioClipAnswerBody())],
    'refused' => [fn () => Http::response([], 500)],
]);

it('keeps to the job\'s time on one clock: the request is given what the frames and the brief left of it, never more than its own timeout', function (int $millisecondsEach, float $briefSeconds, ?float $timeout) {
    $clock = stopStudioClock();
    bindFrameTakingFfmpeg(millisecondsEach: $millisecondsEach, clock: $clock);
    $slowed = false;
    // The brief's first read of the sample library takes $briefSeconds.
    DB::listen(function (QueryExecuted $query) use (&$slowed, $clock, $briefSeconds): void {
        if (! $slowed && str_contains($query->sql, 'studio_samples')) {
            $slowed = true;
            $clock->advance($briefSeconds);
        }
    });
    $timeouts = [];
    Http::fake(function (HttpClientRequest $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response(studioClipAnswerBody());
    });

    $analysis = analyseStudioPlanMedia(studioPlanWithStoredVideo(['duration_ms' => 90_000]));

    $timeout === null
        ? expect($timeouts)->toBe([])->and($analysis->error_code)->toBe(StudioImageAnalysisError::UnexpectedFailure)
        : expect($timeouts)->toBe([$timeout])->and($analysis->status)->toBe(StudioImageAnalysisStatus::Completed);
})->with([
    'frames at once' => [0, 0.0, 70.0],
    // Two seconds a frame, the third stopped at the budget's last second: all 5 s gone, and the request still has its 70.
    'frames at their whole budget' => [2000, 0.0, 70.0],
    // 5 s of frames and 10 s of brief: 80 - 5 - 15.
    'then a slow brief' => [2000, 10.0, 60.0],
    // 5 s of frames and 60 s of brief leave 10, under the least a request is sent with.
    'too little left' => [2000, 60.0, null],
]);

it('sends nothing for a video processing has not made Ready: no frames of its original, nothing paid for', function (MediaStatus $status) {
    $runner = bindFrameTakingFfmpeg();
    Http::fake();
    $plan = studioPlanWithStoredVideo(['status' => $status]);
    MediaAsset::query()->findOrFail($plan->image_asset_id)->variants()->delete();

    $analysis = analyseStudioPlanMedia($plan);

    Http::assertNothingSent();
    expect($runner->calls)->toBe([])
        ->and($analysis->status)->toBe(StudioImageAnalysisStatus::Failed)
        ->and($analysis->error_code)->toBe(StudioImageAnalysisError::ImageUnavailable);
})->with([MediaStatus::Processing, MediaStatus::Failed]);

it('refuses a clip\'s answer that does not say what moves', function () {
    bindFrameTakingFfmpeg();
    Http::fake(['api.openai.com/*' => Http::response(studioImageDescriptionBody())]);

    $analysis = analyseStudioPlanMedia(studioPlanWithStoredVideo());

    expect($analysis->status)->toBe(StudioImageAnalysisStatus::Failed)
        ->and($analysis->error_code)->toBe(StudioImageAnalysisError::InvalidProviderResponse);
});
