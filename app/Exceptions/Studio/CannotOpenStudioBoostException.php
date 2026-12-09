<?php

namespace App\Exceptions\Studio;

use DomainException;

/**
 * Why no comments could be prepared for a post: it is not one that takes
 * comments — not published, hidden, rejected, deleted or gone.
 */
final class CannotOpenStudioBoostException extends DomainException
{
    public static function becausePostIsUnavailable(): self
    {
        return new self('Comments are prepared only for a published post that takes comments.');
    }
}
