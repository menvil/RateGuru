<?php

namespace App\Exceptions\Studio;

use App\Enums\StudioSampleImportError;
use DomainException;

/**
 * Why a file — or pasted text — was not queued for the sample library:
 * reading is not configured, or the file is empty, too large or of a kind the
 * library does not read. Nothing was stored. Who may not manage the library
 * at all is CannotManageStudioSamplesException.
 */
final class CannotRequestStudioSampleImportException extends DomainException
{
    private function __construct(public readonly StudioSampleImportError $error)
    {
        parent::__construct($error->message());
    }

    public static function because(StudioSampleImportError $error): self
    {
        return new self($error);
    }
}
