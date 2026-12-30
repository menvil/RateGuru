<?php

namespace App\Actions\Media;

use App\Enums\MediaFailureCause;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Exceptions\Media\CannotRetryUploadException;
use App\Jobs\GenerateMediaVariantsJob;
use App\Models\FailedJob;
use App\Models\MediaAsset;
use App\Queries\Media\FailedUploadsQuery;
use App\Services\Media\FailedMediaJobReader;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\VideoAssetProcessor;
use App\Services\Media\VideoOriginal;
use App\Support\Media\MediaAssetMetadata;
use App\Support\Media\VideoProcessingQueue;
use App\Support\Observability\DomainLogger;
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
    public function handle(int $assetId): void
    {
        $upload = $this->failed->find($assetId) ?? throw CannotRetryUploadException::becauseItHasNotFailed();

        if ($upload->whyNotRetried !== null) {
            throw CannotRetryUploadException::becauseOf($upload->whyNotRetried);
        }

        $upload->asset->media_type === MediaType::Image
            ? $this->makeCopiesAgain($assetId)
            : $this->processAgain($upload->asset, fromLink: $upload->cause === MediaFailureCause::Download);

        $this->logger->info('media.upload_retried', ['media_asset_id' => $assetId, 'media_type' => $upload->asset->media_type->value]);
    }

    private function processAgain(MediaAsset $asset, bool $fromLink): void
    {
        if (! $fromLink && ! $this->storage->exists(VideoOriginal::of($asset) ?? new MediaLocation($asset->disk, $asset->path))) {
            throw CannotRetryUploadException::becauseItsFileIsGone();
        }

        // The lock a run holds: one that failed the asset a moment ago may not have finished with it.
        $lock = VideoAssetProcessor::lockFor((int) $asset->id);

        if (! $lock->get()) {
            throw CannotRetryUploadException::becauseItCouldNotBeQueued();
        }

        try {
            // First what says since when it waits: Processing before that would read as stuck.
            MediaAssetMetadata::change((int) $asset->id, function (array $metadata): array {
                unset($metadata['processing_started_at'], $metadata['files_removed_at']);

                return [...$metadata, 'retried_at' => now()->toIso8601ZuluString()];
            });

            $changed = MediaAsset::query()
                ->whereKey($asset->id)
                ->where('status', MediaStatus::Failed)
                ->update(['status' => MediaStatus::Processing, 'processing_error' => null]);
        } finally {
            $lock->release();
        }

        if ($changed !== 1) {
            throw CannotRetryUploadException::becauseItHasNotFailed();
        }

        try {
            $this->queue->start((int) $asset->id, $fromLink);
        } catch (Throwable $exception) {
            // Failed again by then, and so listed again.
            report($exception);

            throw CannotRetryUploadException::becauseItCouldNotBeQueued();
        }
    }

    private function makeCopiesAgain(int $assetId): void
    {
        $failures = [];

        foreach ($this->failedJobs->recentMediaJobFailures() as $job) {
            if ($job->jobClass === GenerateMediaVariantsJob::class && $job->mediaAssetId === $assetId) {
                $failures[] = $job->uuid;
            }
        }

        try {
            GenerateMediaVariantsJob::dispatch($assetId);
        } catch (Throwable $exception) {
            report($exception);

            throw CannotRetryUploadException::becauseItCouldNotBeQueued();
        }

        FailedJob::query()->whereIn('uuid', $failures)->delete();
    }
}
