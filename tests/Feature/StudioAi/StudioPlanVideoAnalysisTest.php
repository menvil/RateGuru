<?php

use App\Actions\Posts\FinalizePostMediaAction;
use App\Actions\Studio\AnalyseReadyStudioMediaAction;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\StudioImageAnalysisStatus;
use App\Enums\StudioPlanStatus;
use App\Jobs\ProcessVideoAssetJob;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\StudioPlanImageAnalysis;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

/*
 * A Content Studio draft's video has its poster analysed once the media queue
 * has made it Ready — never sooner, since only processing makes the poster —
 * as the administrator who gave it, of every draft still holding it.
 */

beforeEach(function () {
    Queue::fake();
    configureStudioImageAnalysis();
});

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
