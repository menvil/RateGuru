<?php

namespace App\Jobs;

use App\Models\MediaAsset;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaReferenceChecker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a post's picture where the post's moderation now says it belongs: off
 * the public disk while nothing may show it — the post hidden, rejected or
 * its removal finalised — and back on it once something may
 * (MediaLifecycleService::withdraw() and reinstate()).
 *
 * Decided from what is true when it runs, not from the decision that sent
 * it, so the order the moves of a quick hide and restore run in never
 * matters: whichever runs last finds the post as it is. A move that cannot
 * be made yet — a video still being made, another move or a purge holding
 * the picture — is tried again a little later, a few times; the daily
 * media:withdraw-removed settles anything still left after that. Queued, so
 * a moderator hiding many video posts at once never waits on their files.
 */
final class ReconcilePostPictureJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Waits before the next try, in seconds: a video takes minutes to make. */
    private const array RETRY_IN = [30, 120, 300, 900, 1800];

    /** Its own retries, by release(): a picture that cannot move yet is no failure. */
    public int $tries = 6;

    /** Inside the Redis queue's retry window, like every class the application queues. A move copies the files once, through a local file. */
    public int $timeout = 80;

    public function __construct(
        public readonly int $mediaAssetId,
    ) {
        $this->afterCommit();
    }

    public function handle(MediaLifecycleService $media, MediaReferenceChecker $references): void
    {
        $asset = MediaAsset::withTrashed()->find($this->mediaAssetId);

        if ($asset === null) {
            return;
        }

        try {
            $settled = $references->isServedBeyondRemovedPosts($asset) ? $media->reinstate($asset) : $media->withdraw($asset);
        } catch (Throwable $exception) {
            // A move that failed left everything as it was (MediaLifecycleService): reported, and tried again like one that could not start.
            report($exception);
            $settled = false;
        }

        if ($settled) {
            return;
        }

        $attempt = $this->attempts();

        if ($attempt <= count(self::RETRY_IN)) {
            $this->release(self::RETRY_IN[$attempt - 1]);

            return;
        }

        Log::warning('media.picture_not_reconciled', ['media_asset_id' => $this->mediaAssetId, 'attempts' => $attempt]);
    }
}
