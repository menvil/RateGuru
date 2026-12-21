<?php

namespace App\Services\Push;

use App\Enums\PushSendOutcome;

/** One push's answer from its push service. */
final readonly class PushAttempt
{
    public function __construct(
        public PushSendOutcome $outcome,
        public ?int $httpStatus,
        // What a 429 or 503 asked for, in seconds, when it said.
        public ?int $retryAfter = null,
    ) {}
}
