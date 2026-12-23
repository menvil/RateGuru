<?php

namespace App\Services\Media;

final readonly class MediaCopyOutcome
{
    public function __construct(
        public int $copied,
        public int $failed,
        /** Copies taken away: of what the site has no more. */
        public int $removed,
        /** Whether it got to the last file, rather than to its time or to a store that does not answer. */
        public bool $finished,
        /** Why what the site has no more could not be taken away, though the rest was copied; null when it was. */
        public ?string $notRemoved = null,
        /** Of a finished one: how many files the site has, and how many of those that would not go no store could take. */
        public int $files = 0,
        public int $unfit = 0,
        /** And how many others found another file under their name there. */
        public int $taken = 0,
    ) {}
}
