<?php

namespace App\Exceptions\Translations;

use DomainException;

/**
 * A check of a site text that was not recorded, with what to do about it.
 * Nothing is stored when one is thrown.
 */
final class CannotReviewSiteTextException extends DomainException
{
    public const REASON_NOT_ALLOWED = 'not_allowed';

    public const REASON_UNKNOWN_TEXT = 'unknown_text';

    public const REASON_UNKNOWN_LOCALE = 'unknown_locale';

    public const REASON_MISSING = 'missing';

    public const REASON_CHANGED = 'changed';

    public const REASON_CHECKED_AGAIN = 'checked_again';

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function becauseUserIsNotAllowed(): self
    {
        return new self('You may not check translations.', self::REASON_NOT_ALLOWED);
    }

    public static function becauseTheTextIsUnknown(): self
    {
        return new self('This text is not in the release any more. Reload the page to see the current texts.', self::REASON_UNKNOWN_TEXT);
    }

    public static function becauseLocaleIsNotATarget(): self
    {
        return new self('That language is not one translated into.', self::REASON_UNKNOWN_LOCALE);
    }

    public static function becauseTheLanguageLacksIt(): self
    {
        return new self('This language has no such line yet, so there is nothing to check.', self::REASON_MISSING);
    }

    public static function becauseItChanged(): self
    {
        return new self('A release changed this text since the page was opened. Reload the page and check it again.', self::REASON_CHANGED);
    }

    public static function becauseItWasCheckedAgain(): self
    {
        return new self('Someone checked this text again since the page was opened. Reload the page to see their check.', self::REASON_CHECKED_AGAIN);
    }
}
