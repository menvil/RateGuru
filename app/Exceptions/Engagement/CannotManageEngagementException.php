<?php

namespace App\Exceptions\Engagement;

use DomainException;

/**
 * Why an Engagement admin action wrote nothing. The message is written for
 * the administrator who sees it.
 */
final class CannotManageEngagementException extends DomainException
{
    private const string REASON_NOT_ALLOWED = 'not_allowed';

    private const string REASON_REFUSED = 'refused';

    private function __construct(string $message, private readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function becauseUserIsNotAllowed(): self
    {
        return new self('You can’t manage Engagement any more, so nothing was saved.', self::REASON_NOT_ALLOWED);
    }

    /** A rule refused the change; the message says which. */
    public static function because(string $message): self
    {
        return new self($message, self::REASON_REFUSED);
    }

    public function isNotAllowed(): bool
    {
        return $this->reason === self::REASON_NOT_ALLOWED;
    }
}
