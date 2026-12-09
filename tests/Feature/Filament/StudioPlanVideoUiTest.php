<?php

use App\Enums\MediaStatus;
use App\Enums\MediaTool;
use App\Enums\MediaType;
use App\Enums\MediaVariantName;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\ProcessVideoAssetJob;
use App\Jobs\Studio\AnalyzeStudioPlanImageJob;
use App\Livewire\Admin\StudioPlanImageAnalysisCard;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Content Studio takes a video or an animated GIF the way the site's own
 * upload form does — uploaded or by link, through the same media queue — and
 * shows it on its way, ready to play, or failed. It is analysed once it is
 * processed, never at once.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

it('stores an uploaded video on the draft the moment it is chosen and hands it to the media queue, analysing nothing yet', function () {
    configureStudioImageAnalysis();
    bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [fakeVideoUpload()])
        ->assertHasNoErrors()
        ->assertSet('lockVersion', 2)
        ->assertDispatched('rg-studio-photo-kept', saved: true)
        ->assertViewHas('shownPhoto', fn (array $shown): bool => $shown['kind'] === 'video' && $shown['status'] === 'processing' && $shown['url'] === null)
        ->assertSeeHtml('data-testid="studio-plan-video-processing"')
        ->assertSeeHtml('wire:poll.5s.visible="refreshPhoto" data-testid="studio-plan-video-poll"');

    expect($plan->fresh()->imageAsset)->media_type->toBe(MediaType::Video)->status->toBe(MediaStatus::Processing);
    Queue::assertPushed(ProcessVideoAssetJob::class, 1);
    // The poster it would be analysed by does not exist yet.
    Queue::assertNotPushed(AnalyzeStudioPlanImageJob::class);
});

it('says by the drop zone when a video is too long, storing nothing', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult(['duration' => '120.000000'])]);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [fakeVideoUpload()])
        ->assertHasErrors('photo')
        ->assertSee('This video is longer than 90 seconds.')
        ->assertSet('lockVersion', 1);

    expect($plan->fresh()->image_asset_id)->toBeNull()
        ->and(MediaAsset::query()->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('takes the video a page link brings, as the upload form reads the link, showing its still while it is fetched', function () {
    bindFakeHostResolver(['www.redgifs.com' => ['104.18.0.1']]);
    ytDlpStandIn(ytDlpVideoJson(['thumbnail' => 'https://media.redgifs.com/a-poster.jpg']));
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://www.redgifs.com/watch/aloop')
        ->call('importImage', 'link')
        ->assertHasNoErrors()
        ->assertSet('imageUrl', '')
        ->assertSet('lockVersion', 2)
        ->assertSet('linkedVideoStill', 'https://media.redgifs.com/a-poster.jpg')
        ->assertSeeHtml('src="https://media.redgifs.com/a-poster.jpg"');

    $asset = $plan->fresh()->imageAsset;

    expect($asset)->media_type->toBe(MediaType::Video)->status->toBe(MediaStatus::Processing)
        ->and($asset->metadata['import']['url'])->toBe('https://www.redgifs.com/watch/aloop');
    Queue::assertPushed(ImportVideoAssetJob::class, fn (ImportVideoAssetJob $job): bool => $job->mediaAssetId === $asset->id);
});

it('says by the link what the upload form says of a video too long, storing nothing', function () {
    bindFakeHostResolver(['www.redgifs.com' => ['104.18.0.1']]);
    ytDlpStandIn(ytDlpVideoJson(['duration' => 300]));
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->set('imageUrl', 'https://www.redgifs.com/watch/along')
        ->call('importImage', 'link')
        ->assertHasErrors('imageUrl')
        ->assertSee(__('ui.upload.error_video_too_long', ['seconds' => 90]));

    expect($plan->fresh()->image_asset_id)->toBeNull();
    Queue::assertNothingPushed();
});

it('plays a processed video with its poster, and says so of one that failed', function () {
    $ready = videoAssetWithPosterVariants([], MediaVariantName::PostFeed1280, MediaVariantName::Video720);
    $failed = MediaAsset::factory()->postImage()->create(['media_type' => MediaType::Video, 'status' => MediaStatus::Failed]);

    Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create(['image_asset_id' => $ready->id])->id])
        ->assertViewHas('shownPhoto', fn (array $shown): bool => $shown['status'] === 'ready' && $shown['video'] !== null && $shown['video']['poster'] !== null && in_array('15 s', $shown['details'], true))
        ->assertSeeHtml('data-testid="studio-plan-video"')
        ->assertSeeHtml('poster="'.Storage::disk('public')->url($ready->variants->firstWhere('name', MediaVariantName::PostFeed1280)->path).'"');

    Livewire::test(EditStudioPlan::class, ['record' => StudioPlan::factory()->create(['image_asset_id' => $failed->id])->id])
        ->assertSeeHtml('data-testid="studio-plan-video-failed"')
        ->assertSee('The video couldn’t be processed. Replace it with another file or link.')
        ->assertDontSeeHtml('wire:poll.5s.visible="refreshPhoto"');
});

it('has the analysis card wait for a video or GIF still being processed, or say it failed, offering nothing to send — calling a GIF a GIF', function (MediaType $type, MediaStatus $status, string $notice) {
    configureStudioImageAnalysis();
    $video = MediaAsset::factory()->postImage()->create(['media_type' => $type, 'status' => $status]);
    $plan = StudioPlan::factory()->create(['image_asset_id' => $video->id]);

    Livewire::test(StudioPlanImageAnalysisCard::class, ['planId' => $plan->id, 'imageAssetId' => $video->id])
        ->assertSee($notice)
        ->assertDontSee('Re-run analysis');
})->with([
    'a video processing' => [MediaType::Video, MediaStatus::Processing, 'The video is being processed. It is analysed as soon as it is ready.'],
    'a GIF processing' => [MediaType::Animation, MediaStatus::Processing, 'The GIF is being processed. It is analysed as soon as it is ready.'],
    'a GIF that failed' => [MediaType::Animation, MediaStatus::Failed, 'The GIF couldn’t be processed, so there is nothing to analyse.'],
]);

it('says by the drop zone when the video cannot be checked just now, never leaving the editor waiting', function () {
    Exceptions::fake();
    bindRecordingMediaToolRunner([fn () => throw MediaToolUnavailableException::cannotStart(MediaTool::Ffprobe)]);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->upload('photo', [fakeVideoUpload()])
        ->assertHasErrors('photo')
        ->assertSee('The video couldn’t be checked just now. Try again.')
        ->assertSet('lockVersion', 1);

    expect($plan->fresh()->image_asset_id)->toBeNull();
    Exceptions::assertReported(MediaToolUnavailableException::class);
});

it('lets the temporary upload of a video go once it is stored', function () {
    bindRecordingMediaToolRunner([acceptableFfprobeResult()]);
    $plan = StudioPlan::factory()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->upload('photo', [fakeVideoUpload()])->assertHasNoErrors();

    // The upload itself; Livewire's own note beside it goes with its daily clean-up.
    expect(array_filter(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'), fn (string $file): bool => ! str_ends_with($file, '.json')))->toBe([]);
});

it('keeps the analysis card looking while a video or GIF just made ready has its analysis asked for', function (MediaType $type, string $notice) {
    configureStudioImageAnalysis();
    $video = MediaAsset::factory()->postImage()->create(['media_type' => $type, 'status' => MediaStatus::Ready]);
    $plan = StudioPlan::factory()->create(['image_asset_id' => $video->id]);

    Livewire::test(StudioPlanImageAnalysisCard::class, ['planId' => $plan->id, 'imageAssetId' => $video->id])
        ->assertSee($notice)
        ->assertSeeHtml('wire:poll');
})->with([
    'a video' => [MediaType::Video, 'The video is ready. Its analysis starts in a moment.'],
    'a GIF' => [MediaType::Animation, 'The GIF is ready. Its analysis starts in a moment.'],
]);
