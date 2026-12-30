<?php

namespace App\Support\Media;

use App\Queries\Media\MediaProcessingQuery;
use Carbon\CarbonImmutable;

/**
 * How making uploads ready goes right now, and went over the last day
 * (MediaProcessingQuery). Waiting, working and stuck count different uploads:
 * one past its limit is stuck, whether or not it was begun.
 */
final readonly class MediaProcessingFigures
{
    /**
     * @param  ?int  $working  null where nothing says which have been begun: a photo's copies are made in seconds
     * @param  int  $done  made ready in the last MediaProcessingQuery::WINDOW_HOURS
     * @param  ?CarbonImmutable  $lastDoneAt  the last one made ready, however long ago
     * @param  int  $refused  failed in the same time because the file breaks the upload rules
     * @param  ?CarbonImmutable  $lastFailedAt  the last of those failures
     * @param  ?int  $usualSeconds  the median wait of the last ones made ready; null when there were none lately
     */
    public function __construct(
        public int $waiting,
        public ?int $working,
        public ?CarbonImmutable $waitingSince,
        public int $stuck,
        public ?CarbonImmutable $stuckSince,
        public int $stuckAfterMinutes,
        public int $done,
        public ?CarbonImmutable $lastDoneAt,
        public int $failedDownloads,
        public int $failedProcessing,
        public int $refused,
        public ?CarbonImmutable $lastFailedAt,
        public ?int $usualSeconds,
    ) {}

    public function inProgress(): int
    {
        return $this->waiting + (int) $this->working;
    }

    public function failed(): int
    {
        return $this->failedDownloads + $this->failedProcessing + $this->refused;
    }
}
