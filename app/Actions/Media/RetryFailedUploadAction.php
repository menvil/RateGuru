<?php

namespace App\Actions\Media;

use App\Enums\MediaFailureCause;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Exceptions\Media\CannotRetryUploadException;
use App\Jobs\GenerateMediaVariantsJob;
use App\Models\FailedJob;
use App\Models\MediaAsset;
use App\Models\User;
use App\Queries\Media\FailedUploadsQuery;
use App\Services\Media\FailedMediaJobReader;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\VideoAssetProcessor;
use App\Services\Media\VideoOriginal;
use App\Support\Media\FailedUpload;
use App\Support\Media\MediaAssetMetadata;
use App\Support\Media\VideoProcessingQueue;
use App\Support\Observability\DomainLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Tries again to make an upload ready, at an administrator's word.
 *
 * A video or GIF goes back to Processing and through the queue every new one
 * takes, from where it stopped: from its link if it never came, from its
 * original otherwise. Once ready its post leaves the draft as any does
 * (FinalizePostMediaAction). Its author, told once that it failed, is not told
 * again if it fails again — only when it is ready.
 *
 * A picture's copies are made by a fresh job, and its failed ones are
 * forgotten: should this one fail too, it is listed anew.
 */
final readonly class RetryFailedUploadAction
{
    public function __construct(
        private FailedUploadsQuery $failed,
        private FailedMediaJobReader $failedJobs,
        private MediaStorage $storage,
        private VideoProcessingQueue $queue,
        private DomainLogger $logger,
    ) {}

    /** @throws CannotRetryUploadException */
    public function handle(User $admin, int $assetId): void
    {
        if (! Gate::forUser($admin)->allows('view-media-diagnostics')) {
            throw CannotRetryUploadException::becauseUserIsNotAllowed();
        }

        $type = $this->toRetry($assetId)->asset->media_type;
        $type === MediaType::Image ? $this->makeCopiesAgain($assetId) : $this->processAgain($assetId);

        $this->logger->info('media.upload_retried', ['media_asset_id' => $assetId, 'media_type' => $type->value, 'actor_id' => $admin->id]);
    }

    private function toRetry(int $assetId): FailedUpload
    {
        $upload = $this->failed->find($assetId) ?? throw CannotRetryUploadException::becauseItHasNotFailed();

        if ($upload->whyNotRetried !== null) {
            throw CannotRetryUploadException::becauseOf($upload->whyNotRetried);
        }

        return $upload;
    }

    private function processAgain(int $assetId): void
    {
        // A run that failed it a moment ago may not have finished with it, and media:sweep-videos deletes an old
        // failure's files under the same lock: what it is now is asked once it is held.
        $lock = VideoAssetProcessor::lockFor($assetId);

        if (! $lock->get()) {
            throw CannotRetryUploadException::becauseItCouldNotBeQueued();
        }

        try {
            $upload = $this->toRetry($assetId);
            $fromLink = $upload->cause === MediaFailureCause::Download;

            if (! $fromLink) {
                $this->assertItsFileIsThere($upload->asset);
            }

            // Together: Processing without since when it waits would read as stuck.
            $changed = DB::transaction(function () use ($assetId, $upload): bool {
                // One of an author's at a time, and asked again once it is this one's turn: of two failed drafts of
                // one video, tried again at the same moment, the second finds the first on its way.
                User::query()->whereKey($upload->asset->owner_user_id)->lockForUpdate()->value('id');
                $this->toRetry($assetId);

                $changed = MediaAsset::query()
                    ->whereKey($assetId)
                    ->where('status', MediaStatus::Failed)
                    ->update(['status' => MediaStatus::Processing, 'processing_error' => null]);

                return $changed === 1 && MediaAssetMetadata::change($assetId, function (array $metadata): array {
                    unset($metadata['processing_started_at'], $metadata['files_removed_at']);

                    return [...$metadata, 'retried_at' => now()->toIso8601ZuluString()];
                });
            });
        } finally {
            $lock->release();
        }

        if (! $changed) {
            throw CannotRetryUploadException::becauseItHasNotFailed();
        }

        try {
            $this->queue->start($assetId, $fromLink);
        } catch (Throwable $exception) {
            // Failed again by then, and so listed again.
            report($exception);

            throw CannotRetryUploadException::becauseItCouldNotBeQueued();
        }
    }

    private function assertItsFileIsThere(MediaAsset $video): void
    {
        try {
            $isThere = $this->storage->exists(VideoOriginal::of($video) ?? new MediaLocation($video->disk, $video->path));
        } catch (Throwable $exception) {
            report($exception);

            throw CannotRetryUploadException::becauseTheStorageDoesNotAnswer();
        }

        if (! $isThere) {
            throw CannotRetryUploadException::becauseItsFileIsGone();
        }
    }

    private function makeCopiesAgain(int $assetId): void
    {
        $failures = $this->failedJobs->variantFailureUuids($assetId);
        // It waits from now, not from when it first came.
        MediaAssetMetadata::change($assetId, fn (array $metadata): array => [...$metadata, 'retried_at' => now()->toIso8601ZuluString()]);

        try {
            GenerateMediaVariantsJob::dispatch($assetId);
        } catch (Throwable $exception) {
            report($exception);

            throw CannotRetryUploadException::becauseItCouldNotBeQueued();
        }

        FailedJob::query()->whereIn('uuid', $failures)->delete();
    }
}
