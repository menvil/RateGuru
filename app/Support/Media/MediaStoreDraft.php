<?php

namespace App\Support\Media;

/**
 * A store as an administrator typed it. A secret left empty keeps the one the
 * store has: it is never shown again, so it cannot be typed back.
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
    ) {}
}
