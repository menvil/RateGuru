<?php

namespace App\Exceptions\Engagement;

use DomainException;

/**
 * Why a member could not join a challenge (JoinChallengeAction): its rules not
 * accepted, the challenge not for them, joined already, taking no entries, or
 * every seat taken. The reason is what the site tells them, in their language.
 */
final class CannotJoinChallengeException extends DomainException
{
    public const string RULES = 'rules';

    public const string NOT_FOR_THEM = 'not_for_them';

    public const string JOINED = 'joined';

    public const string CLOSED = 'closed';

    public const string FULL = 'full';

    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function rulesNotAccepted(): self
    {
        return new self(self::RULES, 'Accept the rules, and say you are 18 or older, to join.');
    }

    public static function notForThem(): self
    {
        return new self(self::NOT_FOR_THEM, 'This challenge is not for this member.');
    }

    public static function joinedAlready(): self
    {
        return new self(self::JOINED, 'This member has joined the challenge already.');
    }

    public static function closed(): self
    {
        return new self(self::CLOSED, 'The challenge takes no entries now.');
    }

    public static function full(): self
    {
        return new self(self::FULL, 'Every place in the challenge is taken.');
    }
}
