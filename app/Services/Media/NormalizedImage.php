<?php

namespace App\Services\Media;

final readonly class NormalizedImage
{
    public function __construct(
        public string $bytes,
        public string $mimeType,
        public string $extension,
        public int $byteSize,
        public int $width,
        public int $height,
        /** The SHA-256 of the file it was made from, as it arrived; null where there was none. */
        public ?string $sourceSha256 = null,
    ) {}
}
