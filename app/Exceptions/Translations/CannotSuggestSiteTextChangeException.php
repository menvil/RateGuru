<?php

namespace App\Exceptions\Translations;

use DomainException;

/**
 * A suggested change to the site's own text that was not recorded, or a
 * decision on one that was not made, with what to do about it. Nothing is
 * stored when one is thrown. A reason about the text itself belongs next to
 * the field it was typed in; the others are about the request.
 */
final class CannotSuggestSiteTextChangeException extends DomainException
{
    public const REASON_NOT_ALLOWED = 'not_allowed';

    public const REASON_UNKNOWN_TEXT = 'unknown_text';

    public const REASON_UNKNOWN_LOCALE = 'unknown_locale';

    public const REASON_CHANGED = 'changed';

    public const REASON_EMPTY = 'empty';

    public const REASON_TOO_LONG = 'too_long';

    public const REASON_PLACEHOLDERS = 'placeholders';

    public const REASON_FORMS = 'forms';

    public const REASON_UNCHANGED = 'unchanged';

    public const REASON_UNKNOWN_SUGGESTION = 'unknown_suggestion';

    public const REASON_DECIDED = 'decided';

    public const REASON_NO_REASON = 'no_reason';

    public const REASON_REASON_TOO_LONG = 'reason_too_long';

    public const REASON_AI_FAILED = 'ai_failed';

    public const REASON_BATCHED = 'batched';

    public const REASON_NOT_BATCHED = 'not_batched';

    public const REASON_NOTHING_TO_BATCH = 'nothing_to_batch';

    public const REASON_UNKNOWN_BATCH = 'unknown_batch';

    public const REASON_NOT_LIVE = 'not_live';

    public const REASON_LINE_BUSY = 'line_busy';

    public const REASON_ADDED = 'added';

    public const REASON_ON_SITE = 'on_site';

    public const REASON_NO_QUESTION = 'no_question';

    public const REASON_NOT_A_QUESTION = 'not_a_question';

    public const REASON_A_QUESTION = 'a_question';

    public const REASON_NO_ANSWER = 'no_answer';

    public const REASON_TOO_LONG_NOTE = 'note_too_long';

    public const REASON_NOTE_CHANGED = 'note_changed';

    private const ABOUT_THE_TEXT = [self::REASON_EMPTY, self::REASON_TOO_LONG, self::REASON_PLACEHOLDERS, self::REASON_FORMS, self::REASON_UNCHANGED, self::REASON_NO_QUESTION, self::REASON_NO_ANSWER, self::REASON_TOO_LONG_NOTE];

    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public function isAboutTheText(): bool
    {
        return in_array($this->reason, self::ABOUT_THE_TEXT, true);
    }

    public static function becauseUserIsNotAllowed(): self
    {
        return new self('You may not do this.', self::REASON_NOT_ALLOWED);
    }

    public static function becauseTheTextIsUnknown(): self
    {
        return new self('This text is not in the release any more. Reload the page to see the current texts.', self::REASON_UNKNOWN_TEXT);
    }

    public static function becauseLocaleIsNotATarget(): self
    {
        return new self('That language is not one translated into.', self::REASON_UNKNOWN_LOCALE);
    }

    public static function becauseItChanged(): self
    {
        return new self('A release changed this text since the page was opened. Reload the page to see it.', self::REASON_CHANGED);
    }

    public static function becauseItIsEmpty(): self
    {
        return new self('Write the new text.', self::REASON_EMPTY);
    }

    public static function becauseItIsTooLong(int $limit): self
    {
        return new self("Keep it under {$limit} characters.", self::REASON_TOO_LONG);
    }

    /** @param  list<string>  $placeholders */
    public static function becausePlaceholdersDiffer(array $placeholders): self
    {
        return new self($placeholders === []
            ? 'Add no placeholder: the line has none.'
            : 'Keep '.implode(', ', $placeholders).' as '.(count($placeholders) === 1 ? 'it is' : 'they are').', and add no other.', self::REASON_PLACEHOLDERS);
    }

    public static function becauseFormsDiffer(int $forms): self
    {
        return new self($forms > 1
            ? "Give all {$forms} forms, one for each kind of number, none empty."
            : 'A | separates the forms of a line with a number, and this line has none.', self::REASON_FORMS);
    }

    public static function becauseItIsUnchanged(): self
    {
        return new self('That is what it says already.', self::REASON_UNCHANGED);
    }

    public static function becauseTheSuggestionIsUnknown(): self
    {
        return new self('This suggestion is not there any more. Reload the page to see the current ones.', self::REASON_UNKNOWN_SUGGESTION);
    }

    public static function becauseItWasDecided(): self
    {
        return new self('This suggestion was decided already. Reload the page to see where it stands.', self::REASON_DECIDED);
    }

    public static function becauseThereIsNoReason(): self
    {
        return new self('Say why: the translator reads it.', self::REASON_NO_REASON);
    }

    public static function becauseItIsInABatch(int $batch): self
    {
        return new self("It is in batch #{$batch}, which may have been handed over already: take it out of the batch first.", self::REASON_BATCHED);
    }

    public static function becauseTheLineIsInABatch(int $batch): self
    {
        return new self("This line's accepted change is in batch #{$batch}: take it out of the batch before accepting another.", self::REASON_BATCHED);
    }

    public static function becauseItIsNotInABatch(): self
    {
        return new self('It is not in a batch. Reload the page to see where it stands.', self::REASON_NOT_BATCHED);
    }

    public static function becauseNothingWaitsForABatch(): self
    {
        return new self('No accepted change waits to be put in a batch.', self::REASON_NOTHING_TO_BATCH);
    }

    public static function becauseThereIsNoQuestion(int $limit): self
    {
        return new self("Ask the question, in under {$limit} characters.", self::REASON_NO_QUESTION);
    }

    public static function becauseItIsNotAQuestion(): self
    {
        return new self('This is not a question waiting for an answer. Reload the page to see where it stands.', self::REASON_NOT_A_QUESTION);
    }

    public static function becauseItIsAQuestion(): self
    {
        return new self('A question is answered, not accepted or rejected.', self::REASON_A_QUESTION);
    }

    public static function becauseThereIsNoAnswer(int $limit): self
    {
        return new self("Write the answer, in under {$limit} characters.", self::REASON_NO_ANSWER);
    }

    public static function becauseTheNoteChanged(): self
    {
        return new self('Someone changed this note since you opened it. Open the line again to see it.', self::REASON_NOTE_CHANGED);
    }

    public static function becauseTheNoteIsTooLong(int $limit): self
    {
        return new self("Keep the note under {$limit} characters.", self::REASON_TOO_LONG_NOTE);
    }

    public static function becauseItIsNotOnTheSite(): self
    {
        return new self('Only a change on the site can be reverted. Reload the page to see where it stands.', self::REASON_NOT_LIVE);
    }

    public static function becauseTheLineHasAChangeWaiting(): self
    {
        return new self('This line has a change waiting already: decide it first.', self::REASON_LINE_BUSY);
    }

    public static function becauseItIsOnTheSiteAlready(): self
    {
        return new self('It is on the site already: revert it from History instead, once it shows there.', self::REASON_ON_SITE);
    }

    public static function becauseItAddedTheLine(): self
    {
        return new self('This change added the line, and a line is not taken out from here: suggest the text it should read instead.', self::REASON_ADDED);
    }

    public static function becauseTheBatchIsUnknown(): self
    {
        return new self('This batch is not there any more. Reload the page to see the current ones.', self::REASON_UNKNOWN_BATCH);
    }

    /** The engine gave no draft; the message is the one Translation Center gives for the same failure. */
    public static function becauseTheAiFailed(string $message): self
    {
        return new self($message, self::REASON_AI_FAILED);
    }

    public static function becauseTheReasonIsTooLong(int $limit): self
    {
        return new self("Keep the reason under {$limit} characters.", self::REASON_REASON_TOO_LONG);
    }
}
