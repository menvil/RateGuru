<?php

namespace App\Exceptions\Import;

use RuntimeException;

/**
 * Reported — never thrown at a visitor — when yt-dlp could not solve a site's
 * JavaScript challenge (YouTube's player): it found no runtime to solve it in,
 * or Deno failed at it. The site then lists fewer formats, and in time none.
 * install-bootstrap-runtime installs the pinned Deno; a solver YouTube broke
 * is usually fixed by a newer yt-dlp.
 */
final class YtDlpChallengeUnsolvedException extends RuntimeException
{
    public static function of(string $extractor, string $said): self
    {
        return new self("yt-dlp could not solve {$extractor}'s JavaScript challenge: {$said}");
    }
}
