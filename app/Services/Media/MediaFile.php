<?php

namespace App\Services\Media;

/** A file a media row names, and what the row knows of it: its length and fingerprint, null where it knows neither. */
final readonly class MediaFile
{
    public function __construct(
        public MediaLocation $location,
        public ?int $bytes,
        public ?string $sha256,
    ) {}
}
