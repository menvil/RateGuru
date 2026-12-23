<?php

namespace App\Services\Media\Exceptions;

use RuntimeException;
use Throwable;

/** A file is nowhere it was looked for, and one copy that may have it did not answer. */
final class SilentMediaCopyException extends RuntimeException
{
    public static function of(string $path, Throwable $silence): self
    {
        return new self("The file is nowhere the site could ask, and a copy that may have it does not answer: {$path}.", previous: $silence);
    }
}
