<?php

namespace App\Support\Media;

use App\Enums\MediaFailureCause;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioPlan;
use Carbon\CarbonImmutable;

/**
 * An upload that was not made ready (FailedUploadsQuery): a video or GIF
 * that failed, or a picture whose copies could not be made.
 */
final readonly class FailedUpload
{
    /**
     * @param  string  $reason  what was recorded about it, for an administrator
     * @param  ?string  $whyNotRetried  why trying again is no use; null when it can be tried again
     */
    public function __construct(
        public MediaAsset $asset,
        public MediaFailureCause $cause,
        public string $reason,
        public CarbonImmutable $failedAt,
        public ?string $whyNotRetried,
        public ?Post $post = null,
        public ?StudioPlan $plan = null,
    ) {}

    public function canRetry(): bool
    {
        return $this->whyNotRetried === null;
    }
}
