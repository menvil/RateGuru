<?php

namespace App\Exceptions\Media;

use DomainException;

/**
 * Why a media store was neither connected nor disconnected. The message is
 * written for the administrator who sees it.
 */
final class CannotManageMediaStoreException extends DomainException
{
    public static function becauseUserIsNotAllowed(): self
    {
        return new self('You can’t change where media is kept any more, so nothing was saved.');
    }

    public static function becauseItChanged(): self
    {
        return new self('Someone else changed this service since you opened it. Close it and open it again.');
    }

    public static function becauseMediaIsThere(string $label): self
    {
        return new self("The site keeps its pictures and video at {$label} now. Its keys can be replaced, nothing else, until the site keeps them somewhere else.");
    }

    public static function becauseOf(string $problem): self
    {
        return new self($problem);
    }
}
