<?php

namespace App\Exceptions\Push;

use DomainException;

/**
 * Why a Growth → Notifications action wrote nothing. The message is written
 * for the administrator who sees it.
 */
final class CannotManagePushException extends DomainException
{
    private const string REASON_NOT_ALLOWED = 'not_allowed';

    private const string REASON_STALE = 'stale';

    private const string REASON_REFUSED = 'refused';

    private function __construct(string $message, private readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function becauseUserIsNotAllowed(): self
    {
        return new self('You can’t manage notifications any more, so nothing was saved.', self::REASON_NOT_ALLOWED);
    }

    public static function becauseItChanged(): self
    {
        return new self('Someone saved the notification settings after you opened them. Reload to see their changes.', self::REASON_STALE);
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

    public function isStale(): bool
    {
        return $this->reason === self::REASON_STALE;
    }
}
