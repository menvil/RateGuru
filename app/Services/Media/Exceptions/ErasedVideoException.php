<?php

namespace App\Services\Media\Exceptions;

/** The very file an administrator erased from the site for good, uploaded again. */
final class ErasedVideoException extends VideoIngestException
{
    public static function uploadedAgain(): self
    {
        return new self('This video was removed from the site by its administrators and can’t be used again.');
    }
}
