<?php

namespace App\Exceptions\Media;

use DomainException;

/**
 * Why an upload that failed was not tried again. The message is written for
 * the administrator who sees it.
 */
final class CannotRetryUploadException extends DomainException
{
    public static function becauseUserIsNotAllowed(): self
    {
        return new self('You can’t have uploads tried again any more, so nothing was changed.');
    }

    public static function becauseTheStorageDoesNotAnswer(): self
    {
        return new self('The storage doesn’t say just now whether its file is there. Try again in a minute.');
    }

    public static function becauseItHasNotFailed(): self
    {
        return new self('This upload isn’t failed any more: it was tried again already, or removed.');
    }

    public static function becauseItsFileIsGone(): self
    {
        return new self('Its file isn’t in the storage any more: it needs to be uploaded again.');
    }

    public static function becauseItCouldNotBeQueued(): self
    {
        return new self('It couldn’t be queued just now. Try again in a minute.');
    }

    public static function becauseOf(string $reason): self
    {
        return new self($reason);
    }
}
