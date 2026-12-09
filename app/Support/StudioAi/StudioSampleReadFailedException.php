<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleImportError;
use RuntimeException;

/**
 * Why a piece gave no samples: a fixed reason, and the call's metadata when a
 * request was made. Nothing the provider sent, and no exception of the HTTP
 * client — whose trace holds the request — is kept.
 */
final class StudioSampleReadFailedException extends RuntimeException
{
    public function __construct(
        public readonly StudioSampleImportError $error,
        public readonly ?StudioSampleReadCall $call = null,
    ) {
        parent::__construct("Reading samples failed: {$error->value}.");
    }
}
