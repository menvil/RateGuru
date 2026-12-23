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

    /** @var int|null how many files the site would go without, were it asked to go all the same */
    public private(set) ?int $without = null;

    /** What is missing at the next store cannot be had from the one before any more: the administrator may go on without it. */
    public static function becauseFilesCannotBeHad(int $count, string $label, string $before): self
    {
        $said = $count === 1
            ? "One file isn’t at {$label}, and {$before} doesn’t give it now."
            : number_format($count)." files aren’t at {$label}, and {$before} doesn’t give them now.";
        $exception = new self($said.' You can go on without: what is missing stays missing on the site until it answers again and you press Copy the rest.');
        $exception->without = $count;

        return $exception;
    }

    public static function becauseOf(string $problem): self
    {
        return new self($problem);
    }
}
