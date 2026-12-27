<?php

namespace App\Services\Media;

/**
 * Everything needed to build a MediaAsset for a just-stored file. No
 * canonical URL: disk + path are the identity, resolved at read time by
 * MediaUrlResolver.
 */
final readonly class StoredMedia
{
    public function __construct(
        public string $disk,
        public string $path,
        public ?string $originalFilename,
        public string $mimeType,
        public ?string $extension,
        public int $byteSize,
        public ?int $width,
        public ?int $height,
        /** The SHA-256 of the stored file. */
        public ?string $checksumSha256 = null,
        /** The SHA-256 of the file as it was uploaded, which a normalized picture no longer is. */
        public ?string $sourceSha256 = null,
    ) {}

    public function location(): MediaLocation
    {
        return new MediaLocation($this->disk, $this->path);
    }
}
