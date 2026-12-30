<?php

use App\Actions\Media\RetryFailedUploadAction;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotRetryUploadException;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\ProcessVideoAssetJob;
use App\Jobs\RunMediaAuditJob;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Queries\Media\FailedUploadsQuery;
use App\Services\Media\VideoAssetProcessor;
use App\Services\Media\VideoMediaSweeper;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Trying a failed upload again: from where it stopped, only while it is of
 * use, and without its wait counting from when it first came.
 */
beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Queue::fake();
    Notification::fake();
    $this->author = User::factory()->create();
});

/**
 * A draft post whose video failed, its original kept.
 *
 * @param  array<string, mixed>  $metadata
 * @param  array<string, mixed>  $attributes
 */
function failedVideoPost(User $author, array $metadata = [], array $attributes = []): MediaAsset
{
    [, $asset] = draftVideoPost($author, MediaStatus::Failed);
    Storage::disk('local')->put('media/originals/clip-'.$asset->id.'.mov', 'original');
    $asset->forceFill(['disk' => 'local', 'path' => 'media/originals/clip-'.$asset->id.'.mov', 'processing_error' => 'The video could not be processed.', 'metadata' => $metadata, ...$attributes])->save();

    return $asset;
}

function retryUpload(MediaAsset $asset): MediaAsset
{
    app(RetryFailedUploadAction::class)->handle((int) $asset->id);

    return $asset->refresh();
}

it('puts a failed video back through processing, its wait counted from now', function () {
    $asset = failedVideoPost($this->author, ['processing_started_at' => '2026-12-01T00:00:00Z', 'failure_notified_at' => '2026-12-01T00:05:00Z'], ['created_at' => now()->subDays(5)]);

    retryUpload($asset);

    expect($asset->status)->toBe(MediaStatus::Processing)
        ->and($asset->processing_error)->toBeNull()
        ->and($asset->metadata)->not->toHaveKey('processing_started_at')
        // Told once that it failed, its author hears next that it is ready.
        ->and($asset->metadata)->toHaveKeys(['retried_at', 'failure_notified_at']);
    Queue::assertPushed(ProcessVideoAssetJob::class, fn (ProcessVideoAssetJob $job): bool => $job->mediaAssetId === $asset->id);
    Queue::assertNotPushed(ImportVideoAssetJob::class);

    // Five days old, and not swept as one whose job was lost.
    expect(app(VideoMediaSweeper::class)->failStuck())->toBe(0);
    Carbon::setTestNow(now()->addHours(25));
    expect(app(VideoMediaSweeper::class)->failStuck())->toBe(1);
});

it('processes again from the original of a run that had moved the asset to its master', function () {
    Storage::disk('local')->put('media/originals/kept.mov', 'original');
    $asset = failedVideoPost($this->author, ['original' => ['disk' => 'local', 'path' => 'media/originals/kept.mov']], ['disk' => 'public', 'path' => 'media/post-videos/never-written.mp4']);

    expect(retryUpload($asset)->status)->toBe(MediaStatus::Processing);
});

it('fetches again a video that never came from its link, also once its files were cleared', function () {
    $asset = failedVideoPost($this->author, ['import' => ['url' => 'https://videos.example/clip.mp4?token=abc'], 'files_removed_at' => '2026-12-01T00:00:00Z'], ['path' => 'media/originals/never-stored.mp4']);

    retryUpload($asset);

    expect($asset->status)->toBe(MediaStatus::Processing)
        // Cleared again a week after it fails again.
        ->and($asset->metadata)->not->toHaveKey('files_removed_at')
        ->and($asset->metadata['import']['url'])->toBe('https://videos.example/clip.mp4?token=abc');
    Queue::assertPushed(ImportVideoAssetJob::class, fn (ImportVideoAssetJob $job): bool => $job->mediaAssetId === $asset->id);
});

it('tries again the video of a Content Studio plan still going, and none of one done with', function (string $status, bool $retried) {
    $asset = failedVideoPost($this->author);
    Post::query()->where('image_asset_id', $asset->id)->delete();
    StudioPlan::factory()->create(['image_asset_id' => $asset->id, 'status' => $status]);

    expect(app(FailedUploadsQuery::class)->find($asset->id)?->canRetry())->toBe($retried);
})->with([['draft', true], ['approved', true], ['running', true], ['completed', false], ['cancelled', false]]);

it('refuses what trying again is no use for, says why, and changes nothing', function (Closure $upload, string $why) {
    $asset = $upload($this->author);
    $before = $asset->refresh()->getAttributes();

    expect(fn () => app(RetryFailedUploadAction::class)->handle((int) $asset->id))->toThrow(CannotRetryUploadException::class, $why)
        ->and($asset->refresh()->getAttributes())->toBe($before);
    Queue::assertNothingPushed();
})->with([
    'a file the upload rules refuse' => [fn (User $author) => failedVideoPost($author, ['refused_at' => '2026-12-01T00:00:00Z']), 'it needs another file'],
    'one whose files were cleared' => [fn (User $author) => failedVideoPost($author, ['files_removed_at' => '2026-12-01T00:00:00Z']), 'no longer kept'],
    'one whose file is gone all the same' => [function (User $author) {
        $asset = failedVideoPost($author);
        Storage::disk('local')->delete($asset->path);

        return $asset;
    }, 'isn’t in the storage any more'],
    'one no draft waits for' => [function (User $author) {
        $asset = failedVideoPost($author);
        Post::query()->where('image_asset_id', $asset->id)->update(['status' => PostStatus::Deleted]);

        return $asset;
    }, 'Nothing waits for it'],
    'one that is ready' => [fn (User $author) => draftVideoPost($author, MediaStatus::Ready)[1], 'isn’t failed any more'],
    'one being processed' => [fn (User $author) => draftVideoPost($author, MediaStatus::Processing)[1], 'isn’t failed any more'],
    'a picture whose copies were made' => [fn () => MediaAsset::factory()->postImage()->create(), 'isn’t failed any more'],
]);

it('waits for a run that has not let go of the video yet', function () {
    $asset = failedVideoPost($this->author);
    $lock = VideoAssetProcessor::lockFor($asset->id);
    $lock->get();

    try {
        expect(fn () => retryUpload($asset))->toThrow(CannotRetryUploadException::class, 'Try again in a minute')
            ->and($asset->refresh()->status)->toBe(MediaStatus::Failed);
    } finally {
        $lock->release();
    }

    expect(retryUpload($asset)->status)->toBe(MediaStatus::Processing);
});

it('leaves a video that could not be queued failed, and listed', function () {
    $asset = failedVideoPost($this->author);
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('redis is away'));
    app()->instance(Dispatcher::class, $dispatcher);

    expect(fn () => retryUpload($asset))->toThrow(CannotRetryUploadException::class, 'couldn’t be queued')
        ->and($asset->refresh()->status)->toBe(MediaStatus::Failed)
        ->and($asset->processing_error)->toBe('The video could not be queued for processing.')
        ->and(app(FailedUploadsQuery::class)->find($asset->id)?->canRetry())->toBeTrue();
});

it('makes a picture\'s copies by a fresh job and forgets its failed ones, never another\'s', function () {
    [$picture, $other] = MediaAsset::factory()->postImage()->count(2)->create();
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id)), failedAt: now()->subHour()->toDateTimeString());
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id, force: true)));
    $kept = [
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($other->id))),
        insertFailedJobRow(RunMediaAuditJob::class, serialize(new RunMediaAuditJob)),
    ];

    app(RetryFailedUploadAction::class)->handle($picture->id);

    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
    Queue::assertPushed(GenerateMediaVariantsJob::class, fn (GenerateMediaVariantsJob $job): bool => $job->mediaAssetId === $picture->id && ! $job->force);
    expect(DB::table('failed_jobs')->orderBy('id')->pluck('uuid')->all())->toBe($kept)
        ->and(app(FailedUploadsQuery::class)->find($picture->id))->toBeNull();
});

it('lists the failures of the last month, the newest first, each with what it is for', function () {
    Carbon::setTestNow('2026-12-30 12:00:00');
    $video = failedVideoPost($this->author, attributes: ['updated_at' => now()->subHours(2)]);
    failedVideoPost($this->author, attributes: ['updated_at' => now()->subDays(31)]);
    $picture = MediaAsset::factory()->postImage()->create();
    $post = Post::factory()->create(['image_asset_id' => $picture->id]);
    foreach ([3, 1] as $hours) {
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id)), "RuntimeException: {$hours} hours ago", now()->subHours($hours)->toDateTimeString());
    }
    $unheld = MediaAsset::factory()->create(['media_type' => MediaType::Animation, 'status' => MediaStatus::Failed, 'updated_at' => now()->subHours(5)]);

    $failed = app(FailedUploadsQuery::class)->recent();

    expect(array_map(fn ($upload): int => $upload->asset->id, $failed))->toBe([$picture->id, $video->id, $unheld->id])
        ->and($failed[0]->reason)->toBe('RuntimeException: 1 hours ago')
        ->and($failed[0]->post?->is($post))->toBeTrue()
        ->and($failed[0]->canRetry())->toBeTrue()
        ->and($failed[1]->reason)->toBe('The video could not be processed.')
        ->and($failed[1]->post?->user?->username)->toBe($this->author->username)
        ->and($failed[2]->reason)->toBe('No reason was recorded.')
        ->and($failed[2]->canRetry())->toBeFalse();
});
