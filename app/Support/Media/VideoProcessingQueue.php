<?php

namespace App\Support\Media;

use App\Enums\MediaStatus;
use App\Jobs\ImportVideoAssetJob;
use App\Jobs\ProcessVideoAssetJob;
use App\Models\MediaAsset;
use Throwable;

/**
 * Starts a video or animated GIF on its way through the media queue, the one
 * way every new one takes — a member's post (CreatePostAction) and a Content
 * Studio draft (SetStudioPlanVideoAction) alike: a linked one is fetched
 * first (ImportVideoAssetJob), an uploaded one is processed as it is
 * (ProcessVideoAssetJob). Either job runs after the caller's transaction
 * commits, so a rolled-back write queues nothing.
 *
 * A job that cannot be queued would leave nothing to ever settle the asset:
 * it fails at once instead — so it never counts against its owner's videos
 * still processing — and the error goes up, for the caller to tell.
 */
final class VideoProcessingQueue
{
    /**
     * @throws Throwable when the job could not be queued; the asset has failed by then
     */
    public function start(int $assetId, bool $fromLink): void
    {
        try {
            $fromLink
                ? ImportVideoAssetJob::dispatch($assetId)->afterCommit()
                : ProcessVideoAssetJob::dispatch($assetId)->afterCommit();
        } catch (Throwable $exception) {
            MediaAsset::query()
                ->whereKey($assetId)
                ->where('status', MediaStatus::Processing)
                ->update(['status' => MediaStatus::Failed, 'processing_error' => 'The video could not be queued for processing.']);

            throw $exception;
        }
    }
}
