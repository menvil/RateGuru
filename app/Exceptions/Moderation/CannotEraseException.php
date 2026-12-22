<?php

namespace App\Exceptions\Moderation;

use DomainException;

final class CannotEraseException extends DomainException
{
    public static function becauseUserIsNotAllowed(): self
    {
        return new self('Only an administrator can erase content.');
    }

    public static function becauseReasonIsRequired(): self
    {
        return new self('Erasing requires an internal reason.');
    }

    public static function becausePostIsGone(): self
    {
        return new self('This post is no longer there.');
    }

    public static function becauseMediaIsBusy(): self
    {
        return new self('A file of it is being processed right now. Try again in a few minutes.');
    }

    public static function becauseContentChanged(): self
    {
        return new self('What this erases has changed since you opened it. Look at the list again.');
    }

    public static function becauseOfTheDailyLimit(int $limit): self
    {
        return new self("No more than {$limit} pictures and videos can be erased in 24 hours. The rest wait: hide them until then.");
    }
}
