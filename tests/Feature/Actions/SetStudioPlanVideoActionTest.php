<?php

use App\Actions\Studio\SetStudioPlanVideoAction;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\ProcessVideoAssetJob;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\Exceptions\VideoTooLongException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * A Draft's video, set by an administrator through the path a member's video
 * post takes: checked by ffprobe and stored before the transaction, an asset
 * waiting to be processed and owned by the administrator, the previous photo
 * released once it is in place, and the media queue taking it after the
 * commit — a link fetched first, an upload processed as it is.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
});

it('stores an uploaded video as the draft\'s media, waiting to be processed, and hands it to the media queue', function () {
    $runner = bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    $admin = User::factory()->admin()->create();
    $persona = User::factory()->persona()->create();
    $plan = StudioPlan::factory()->authoredBy($persona)->create();

    app(SetStudioPlanVideoAction::class)->fromFile($admin, $plan, fakeVideoUpload(), 1);

    $asset = MediaAsset::query()->findOrFail($plan->fresh()->image_asset_id);

    expect($asset)
        ->kind->toBe(MediaKind::PostImage)
        ->media_type->toBe(MediaType::Video)
        ->status->toBe(MediaStatus::Processing)
        ->visibility->toBe(MediaVisibility::Private)
        ->owner_user_id->toBe($admin->id)
        ->and([$asset->width, $asset->height, $asset->duration_ms])->toBe([1080, 1920, 15_000])
        ->and($plan->fresh()->lock_version)->toBe(2)
        // The copy the caller holds is the plan as it is now.
        ->and($plan->image_asset_id)->toBe($asset->id)
        ->and($runner->calls)->toHaveCount(1);
    Storage::disk('local')->assertExists($asset->path);
    Queue::assertPushed(ProcessVideoAssetJob::class, fn (ProcessVideoAssetJob $job): bool => $job->mediaAssetId === $asset->id);
    Queue::assertNotPushed(GenerateMediaVariantsJob::class);
});

it('takes an animated GIF as a silent animation', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult(gif: true)]);
    $plan = StudioPlan::factory()->create();

    app(SetStudioPlanVideoAction::class)->fromFile(User::factory()->admin()->create(), $plan, fakeVideoUpload('loop.gif'), 1);

    expect($plan->fresh()->imageAsset)->media_type->toBe(MediaType::Animation)->status->toBe(MediaStatus::Processing);
    Queue::assertPushed(ProcessVideoAssetJob::class, 1);
});

it('gives the draft the video a link brings, to be fetched by the media queue, and keeps the link as where it came from', function () {
    $admin = User::factory()->admin()->create();
    $plan = StudioPlan::factory()->create();

    app(SetStudioPlanVideoAction::class)->fromLink($admin, $plan, 'https://www.redgifs.com/watch/somevideo', 'https://www.redgifs.com/watch/somevideo', 1);

    $asset = MediaAsset::query()->findOrFail($plan->fresh()->image_asset_id);

    expect($asset)
        ->media_type->toBe(MediaType::Video)
        ->status->toBe(MediaStatus::Processing)
        ->owner_user_id->toBe($admin->id)
        ->and($asset->metadata['import']['url'])->toBe('https://www.redgifs.com/watch/somevideo')
        ->and($plan->fresh()->lock_version)->toBe(2);
    Queue::assertPushed(ImportVideoAssetJob::class, fn (ImportVideoAssetJob $job): bool => $job->mediaAssetId === $asset->id);
    Queue::assertNotPushed(ProcessVideoAssetJob::class);
});

it('replaces the draft\'s photo with the video, releasing the photo only once the video is in place', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    $plan = StudioPlan::factory()->withImage()->create();
    $photo = $plan->imageAsset;

    app(SetStudioPlanVideoAction::class)->fromFile(User::factory()->admin()->create(), $plan, fakeVideoUpload(), 1);

    expect($plan->fresh()->image_asset_id)->not->toBe($photo->id)
        ->and(MediaAsset::withTrashed()->find($photo->id)->trashed())->toBeTrue();
});

it('refuses a video longer than the site takes, storing nothing and changing nothing', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult(['duration' => '120.000000'])]);
    $plan = StudioPlan::factory()->create();

    expect(fn () => app(SetStudioPlanVideoAction::class)->fromFile(User::factory()->admin()->create(), $plan, fakeVideoUpload(), 1))
        ->toThrow(VideoTooLongException::class);

    expect($plan->fresh())->image_asset_id->toBeNull()->lock_version->toBe(1)
        ->and(MediaAsset::query()->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

it('refuses a video from an editor drawn before the draft changed, removing the file it stored', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    $plan = StudioPlan::factory()->create(['lock_version' => 2]);

    expect(fn () => app(SetStudioPlanVideoAction::class)->fromFile(User::factory()->admin()->create(), $plan, fakeVideoUpload(), 1))
        ->toThrow(CannotManageStudioPlanException::class);

    expect($plan->fresh()->image_asset_id)->toBeNull()
        ->and(MediaAsset::query()->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

it('removes the file it stored when the draft changed while the video was being checked', function () {
    $plan = StudioPlan::factory()->create();
    // Another editor saves the draft while ffprobe reads the upload.
    $runner = bindRecordingMediaToolRunner([function () use ($plan) {
        StudioPlan::query()->whereKey($plan->id)->update(['lock_version' => 2]);

        return acceptableFfprobeResult();
    }]);

    expect(fn () => app(SetStudioPlanVideoAction::class)->fromFile(User::factory()->admin()->create(), $plan, fakeVideoUpload(), 1))
        ->toThrow(CannotManageStudioPlanException::class);

    // Checked and stored, then refused under the lock — and the stored file gone with the refusal.
    expect($runner->calls)->toHaveCount(1)
        ->and($plan->fresh())->image_asset_id->toBeNull()->lock_version->toBe(2)
        ->and(MediaAsset::query()->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
});

it('lets no one but an administrator who manages plans give a draft a video', function () {
    $plan = StudioPlan::factory()->create();

    expect(fn () => app(SetStudioPlanVideoAction::class)->fromLink(User::factory()->create(), $plan, 'https://example.com/clip.mp4', null, 1))
        ->toThrow(CannotManageStudioPlanException::class);

    expect($plan->fresh()->image_asset_id)->toBeNull();
    Queue::assertNothingPushed();
});

it('fails the video at once when the media queue cannot take it, so it never waits for good', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('The queue is down.'));
    $plan = StudioPlan::factory()->create();

    app(SetStudioPlanVideoAction::class)->fromFile(User::factory()->admin()->create(), $plan, fakeVideoUpload(), 1);

    expect($plan->fresh()->imageAsset)->status->toBe(MediaStatus::Failed)
        ->processing_error->toBe('The video could not be queued for processing.');
});
