<?php

namespace App\Support\StudioAi;

/**
 * What one request to the Responses API came to (StudioResponsesApi): the
 * answer's object, or why there is none — a value both generation error
 * enums have — and what can be known of the call without its content.
 */
final readonly class StudioResponsesOutcome
{
    /** @param  array<mixed>|null  $answer */
    public function __construct(
        public ?array $answer,
        public ?string $error,
        public string $model,
        public int $latencyMs,
        public ?string $requestId = null,
        public ?int $httpStatus = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?int $totalTokens = null,
    ) {}

    /** Whether a request was made at all: one refused before sending has nothing to tell. */
    public function wasSent(): bool
    {
        return $this->error !== 'not_configured';
    }
}
