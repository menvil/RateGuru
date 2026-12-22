<?php

namespace App\Services\Media;

final readonly class MediaCopyOutcome
{
    public function __construct(
        public int $copied,
        public int $failed,
        /** Whether it got to the last file, rather than to its time or to a store that does not answer. */
        public bool $finished,
    ) {}
}
