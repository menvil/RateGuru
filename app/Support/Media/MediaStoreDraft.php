<?php

namespace App\Support\Media;

/**
 * A store as an administrator typed it. A secret left empty keeps the one the
 * store has: it is never shown again, so it cannot be typed back. The zone and
 * its token are the CDN's in front of Cloudflare R2 (MediaCdn).
 */
final readonly class MediaStoreDraft
{
    public function __construct(
        public string $endpoint,
        public string $publicBucket,
        public string $privateBucket,
        public string $publicKey,
        public string $privateKey,
        #[\SensitiveParameter] public string $publicSecret = '',
        #[\SensitiveParameter] public string $privateSecret = '',
        public string $cdnZone = '',
        #[\SensitiveParameter] public string $cdnToken = '',
    ) {}
}
