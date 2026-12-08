<?php

namespace App\Exceptions\Studio;

use App\Enums\StudioSampleImportStatus;
use DomainException;

/**
 * Why an administrator's Save, Discard, Remove from library or Restore in the
 * sample library wrote nothing. Each reason has its own code, so the screen
 * says what happened rather than a generic error.
 */
final class CannotManageStudioSamplesException extends DomainException
{
    private function __construct(string $message, public readonly string $reason, public readonly ?StudioSampleImportStatus $status = null)
    {
        parent::__construct($message);
    }

    public static function becauseUserIsNotAllowed(): self
    {
        return new self('User is not allowed to manage the sample library.', 'not_allowed');
    }

    public static function becauseImportIsGone(): self
    {
        return new self('The sample import no longer exists.', 'gone');
    }

    /** It is not in the state the operation is for: saved or discarded already, or still being read. */
    public static function becauseOfItsStatus(StudioSampleImportStatus $status): self
    {
        return new self("The sample import is {$status->value}.", 'status', $status);
    }

    /** The sample is gone, or is no sample of the library — still pending its import's review. */
    public static function becauseSampleIsNotInLibrary(): self
    {
        return new self('The sample is not in the library.', 'sample_gone');
    }

    public function isNotAllowed(): bool
    {
        return $this->reason === 'not_allowed';
    }

    public function isGone(): bool
    {
        return $this->reason === 'gone' || $this->reason === 'sample_gone';
    }
}
