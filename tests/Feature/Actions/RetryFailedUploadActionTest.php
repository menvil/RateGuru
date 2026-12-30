<?php

use App\Actions\Media\RetryFailedUploadAction;
use App\Actions\Posts\FinalizePostMediaAction;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\PostStatus;
use App\Exceptions\Media\CannotRetryUploadException;
use App\Jobs\GenerateMediaVariantsJob;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\ProcessVideoAssetJob;
use App\Jobs\RunMediaAuditJob;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Models\User;
use App\Notifications\VideoPostProcessedNotification;
use App\Queries\Media\FailedUploadsQuery;
use App\Queries\Media\MediaProcessingQuery;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\VideoAssetProcessor;
use App\Services\Media\VideoMediaSweeper;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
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
    app(RetryFailedUploadAction::class)->handle(User::factory()->admin()->create(), (int) $asset->id);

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

    expect(fn () => app(RetryFailedUploadAction::class)->handle(User::factory()->admin()->create(), (int) $asset->id))->toThrow(CannotRetryUploadException::class, $why)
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
    'one whose author may not post' => [fn () => failedVideoPost(User::factory()->banned()->create()), 'may not post now'],
    'one its author deleted since' => [fn (User $author) => failedVideoPost($author, attributes: ['path' => MediaLifecycleService::WITHDRAWN_DIRECTORY.'/media/post-videos/x.mp4']), 'isn’t failed any more'],
    'one that is ready' => [fn (User $author) => draftVideoPost($author, MediaStatus::Ready)[1], 'isn’t failed any more'],
    'one being processed' => [fn (User $author) => draftVideoPost($author, MediaStatus::Processing)[1], 'isn’t failed any more'],
    'a picture whose copies were made' => [fn () => MediaAsset::factory()->postImage()->create(), 'isn’t failed any more'],
]);

it('is for administrators alone, whoever calls it', function (Closure $user) {
    $asset = failedVideoPost($this->author);
    $picture = MediaAsset::factory()->postImage()->create(['owner_user_id' => $this->author->id]);
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id)));

    foreach ([$asset->id, $picture->id] as $id) {
        expect(fn () => app(RetryFailedUploadAction::class)->handle($user($this->author), $id))->toThrow(CannotRetryUploadException::class, 'nothing was changed');
    }

    expect($asset->refresh()->status)->toBe(MediaStatus::Failed)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
    Queue::assertNothingPushed();
})->with([
    'a moderator' => [fn () => User::factory()->moderator()->create()],
    'the author' => [fn (User $author) => $author],
]);

it('leaves what one retry wrote alone when another came too late', function () {
    $asset = failedVideoPost($this->author);
    $first = retryUpload($asset)->metadata['retried_at'];
    Carbon::setTestNow(now()->addMinutes(5));

    expect(fn () => retryUpload($asset))->toThrow(CannotRetryUploadException::class, 'isn’t failed any more')
        ->and($asset->refresh()->metadata['retried_at'])->toBe($first);
    Queue::assertPushed(ProcessVideoAssetJob::class, 1);
});

it('keeps the files of a video tried again while the sweep of old failures runs', function () {
    // Failed long enough ago for its files to go, and found by the sweep just before it is tried again.
    $asset = failedVideoPost($this->author, attributes: ['updated_at' => now()->subDays(8)]);
    $other = failedVideoPost($this->author, attributes: ['updated_at' => now()->subDays(8)]);
    config(['media.lifecycle.video_original_retention_days' => 7]);
    $tried = false;
    DB::listen(function (QueryExecuted $query) use ($asset, &$tried): void {
        if (! $tried && str_contains($query->sql, 'files_removed_at') && str_contains($query->sql, 'limit 200')) {
            $tried = true;
            retryUpload($asset);
        }
    });

    expect(app(VideoMediaSweeper::class)->removeFailedFiles())->toBe(1)
        ->and($tried)->toBeTrue()
        ->and($asset->refresh()->status)->toBe(MediaStatus::Processing)
        ->and($asset->metadata)->not->toHaveKey('files_removed_at')
        ->and($other->refresh()->metadata)->toHaveKey('files_removed_at');
    Storage::disk('local')->assertExists($asset->path);
    Storage::disk('local')->assertMissing($other->path);
});

it('leaves a failed video\'s files alone while a run or a retry holds it', function () {
    $asset = failedVideoPost($this->author, attributes: ['updated_at' => now()->subDays(8)]);
    $lock = VideoAssetProcessor::lockFor($asset->id);
    $lock->get();

    try {
        expect(app(VideoMediaSweeper::class)->removeFailedFiles())->toBe(0);
    } finally {
        $lock->release();
    }

    expect(app(VideoMediaSweeper::class)->removeFailedFiles())->toBe(1);
});

it('publishes the draft of a video made ready the second time, and tells its author that alone', function () {
    $author = User::factory()->trusted()->create();
    $asset = failedVideoPost($author, ['failure_notified_at' => '2026-12-01T00:05:00Z']);
    $post = Post::query()->where('image_asset_id', $asset->id)->sole();
    retryUpload($asset);

    // It fails once more, unheard; then it is tried again and comes out.
    (new ProcessVideoAssetJob($asset->id))->failed(new RuntimeException('no space'));
    Notification::assertNothingSent();
    retryUpload($asset);
    $asset->forceFill(['status' => MediaStatus::Ready])->save();
    app(FinalizePostMediaAction::class)->ready($asset);

    expect($post->refresh()->status)->toBe(PostStatus::Published);
    Notification::assertSentToTimes($author, VideoPostProcessedNotification::class, 1);
});

it('never publishes what its author has posted again since', function (array $first, array $second, bool $retried, ?PostStatus $status = PostStatus::Published) {
    $asset = failedVideoPost($this->author, attributes: $first);
    [$post] = draftVideoPost($this->author, MediaStatus::Ready, attributes: ['status' => $status]);
    MediaAsset::query()->findOrFail($post->image_asset_id)->forceFill($second)->save();

    expect(app(FailedUploadsQuery::class)->find($asset->id)?->whyNotRetried)
        ->toBe($retried ? null : "Its author has the same video in another post: #{$post->id}.");
})->with(function () {
    $link = fn (string $url): array => ['metadata' => ['origin' => ['link' => $url]]];
    $file = ['source_sha256' => str_repeat('a', 64)];

    return [
        'the same file' => [$file, $file, false],
        'the same link' => [$link('https://videos.example/1'), $link('https://videos.example/1'), false],
        'the same link, from before the page it was taken from was recorded' => [['metadata' => ['import' => ['url' => 'https://videos.example/1.mp4']]], ['metadata' => ['import' => ['url' => 'https://videos.example/1.mp4']]], false],
        'the same file, turned down by a moderator' => [$file, $file, false, PostStatus::Rejected],
        'the same file, deleted by its author again' => [$file, $file, true, PostStatus::Deleted],
        'another file' => [$file, ['source_sha256' => str_repeat('b', 64)], true],
        'another link' => [$link('https://videos.example/1'), $link('https://videos.example/2'), true],
        'nothing known of either' => [[], [], true],
    ];
});

it('tries only one of two failed drafts of the same video again, whichever comes first', function (string $first) {
    Carbon::setTestNow('2026-12-30 12:00:00');
    $older = failedVideoPost($this->author, attributes: ['source_sha256' => str_repeat('a', 64), 'created_at' => now()->subHours(3)]);
    $newer = failedVideoPost($this->author, attributes: ['source_sha256' => str_repeat('a', 64), 'created_at' => now()->subHours(2)]);
    [$tried, $left] = $first === 'older' ? [$older, $newer] : [$newer, $older];

    retryUpload($tried);

    expect(fn () => retryUpload($left))->toThrow(CannotRetryUploadException::class, 'in another post: #'.Post::query()->where('image_asset_id', $tried->id)->value('id'))
        ->and($left->refresh()->status)->toBe(MediaStatus::Failed);
})->with(['older', 'newer']);

it('tries only one of two failed drafts of the same video again at the same moment', function () {
    [$one, $other] = [failedVideoPost($this->author, attributes: ['source_sha256' => str_repeat('a', 64)]), failedVideoPost($this->author, attributes: ['source_sha256' => str_repeat('a', 64)])];
    // The other is tried again after this one was found fit to be, and before it is changed.
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('exists')->twice()->andReturnUsing(function (MediaLocation $location) use ($one, $other): bool {
        if ($location->path === $one->path) {
            retryUpload($other);
        }

        return true;
    });
    app()->instance(MediaStorage::class, $storage);

    expect(fn () => retryUpload($one))->toThrow(CannotRetryUploadException::class, 'in another post')
        ->and([$one->refresh()->status, $other->refresh()->status])->toBe([MediaStatus::Failed, MediaStatus::Processing]);
    Queue::assertPushed(ProcessVideoAssetJob::class, 1);
});

it('minds neither another author\'s post of the same file nor one made before', function () {
    $file = ['source_sha256' => str_repeat('a', 64)];
    [, $before] = draftVideoPost($this->author, MediaStatus::Ready, attributes: ['status' => PostStatus::Published]);
    $before->forceFill($file)->save();
    $asset = failedVideoPost($this->author, attributes: $file);
    [, $theirs] = draftVideoPost(User::factory()->create(), MediaStatus::Ready, attributes: ['status' => PostStatus::Published]);
    $theirs->forceFill($file)->save();

    expect(app(FailedUploadsQuery::class)->find($asset->id)?->canRetry())->toBeTrue();
});

it('says so when the storage does not answer, and changes nothing', function () {
    $asset = failedVideoPost($this->author);
    $storage = Mockery::mock(MediaStorage::class);
    $storage->shouldReceive('exists')->andThrow(new RuntimeException('timed out'));
    app()->instance(MediaStorage::class, $storage);

    expect(fn () => retryUpload($asset))->toThrow(CannotRetryUploadException::class, 'The storage doesn’t say')
        ->and($asset->refresh()->status)->toBe(MediaStatus::Failed);
    // Given back: the next try is not told to wait.
    $lock = VideoAssetProcessor::lockFor($asset->id);
    expect($lock->get())->toBeTrue();
    $lock->release();
});

it('finds a picture\'s failures however many others failed since, and mistakes no other id for its', function () {
    $picture = MediaAsset::factory()->postImage()->create();
    insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id)), failedAt: now()->subDays(2)->toDateTimeString());

    foreach (range(1, 51) as $i) {
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob((int) ($i.$picture->id))));
    }

    app(RetryFailedUploadAction::class)->handle(User::factory()->admin()->create(), $picture->id);

    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
    expect(DB::table('failed_jobs')->count())->toBe(51);
});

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

    app(RetryFailedUploadAction::class)->handle(User::factory()->admin()->create(), $picture->id);

    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
    Queue::assertPushed(GenerateMediaVariantsJob::class, fn (GenerateMediaVariantsJob $job): bool => $job->mediaAssetId === $picture->id && ! $job->force);
    expect($picture->refresh()->metadata)->toHaveKey('retried_at')
        ->and(DB::table('failed_jobs')->orderBy('id')->pluck('uuid')->all())->toBe($kept)
        ->and(app(FailedUploadsQuery::class)->find($picture->id))->toBeNull();
});

it('lists no picture that has got its copies since, some other way', function () {
    Carbon::setTestNow('2026-12-30 12:00:00');
    [$mended, $partly, $rewritten] = MediaAsset::factory()->postImage()->count(3)->create();
    foreach ([$mended, $partly, $rewritten] as $picture) {
        insertFailedJobRow(GenerateMediaVariantsJob::class, serialize(new GenerateMediaVariantsJob($picture->id)), failedAt: now()->subHour()->toDateTimeString());
    }
    MediaVariant::factory()->create(['media_asset_id' => $mended->id, 'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)]);
    // One copy, made before the rest failed.
    MediaVariant::factory()->create(['media_asset_id' => $partly->id, 'created_at' => now()->subMinutes(61), 'updated_at' => now()->subMinutes(61)]);
    // Its file was lost, and Regenerate wrote over the row there was.
    MediaVariant::factory()->create(['media_asset_id' => $rewritten->id, 'created_at' => now()->subDays(9), 'updated_at' => now()->subMinutes(5)]);

    expect(array_map(fn ($upload): int => $upload->asset->id, app(FailedUploadsQuery::class)->recent()))->toBe([$partly->id])
        ->and(app(FailedUploadsQuery::class)->find($mended->id))->toBeNull()
        ->and(app(FailedUploadsQuery::class)->find($rewritten->id))->toBeNull()
        ->and(app(MediaProcessingQuery::class)->photos())->failedProcessing->toBe(1)->done->toBe(1);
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
