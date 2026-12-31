<?php

namespace App\Jobs;

use App\Models\MediaAsset;
use App\Services\Media\MediaVariantGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateMediaVariantsJob implements ShouldQueue
{
    use Queueable;

    /**
     * Four attempts, because `backoff` declares three waits: Laravel applies
     * one delay BETWEEN attempts, so `tries = 3` spends only the 10s and 60s
     * tiers and the 300s one is never reached. The tiers are the intent — a
     * variant generation that fails twice in a minute is usually waiting on
     * something slower than a retry loop.
     */
    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /**
     * Inside the Redis queue's retry window with a margin, like every class
     * the application queues: a run still going when `retry_after` passes is
     * handed to another worker as if its own had died. Every variant of the
     * largest master the ingest accepts is made in a few seconds.
     */
    public int $timeout = 80;

    public function __construct(
        public readonly int $mediaAssetId,
        public readonly bool $force = false,
    ) {}

    public function handle(MediaVariantGenerator $generator): void
    {
        $asset = MediaAsset::withTrashed()->find($this->mediaAssetId);

        if ($asset === null) {
            Log::warning('GenerateMediaVariantsJob: media asset not found, skipping.', ['media_asset_id' => $this->mediaAssetId]);

            return;
        }

        try {
            $generator->generateAll($asset, force: $this->force);
        } catch (Throwable $exception) {
            Log::error('GenerateMediaVariantsJob: variant generation failed.', [
                'media_asset_id' => $this->mediaAssetId,
                // Real per-dispatch UUID even under the sync queue (unlike
                // $this->job->getJobId(), which SyncJob hardcodes to '').
                'job_uuid' => $this->job?->uuid(),
                'attempt' => $this->attempts(),
                'exception_class' => $exception::class,
            ]);

            throw $exception;
        }
    }
}
