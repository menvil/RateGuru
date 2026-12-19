<?php

namespace App\Services\Media;

/**
 * Whether this PHP's GD can write AVIF. The function exists only in a GD
 * built with libavif, and gd_info() says whether that build can use it;
 * where either is missing no AVIF copy is made and pages offer WebP alone.
 * Asked of the running PHP each time, never cached or configured: a host
 * whose PHP gains AVIF makes the copies from then on.
 *
 * Constructed with an answer, it gives that one instead — how a test turns
 * AVIF off, or on for a processor that encodes nothing.
 */
final readonly class AvifEncoding
{
    public function __construct(private ?bool $available = null) {}

    public function available(): bool
    {
        return $this->available ?? (function_exists('imageavif') && (bool) (gd_info()['AVIF Support'] ?? false));
    }
}
