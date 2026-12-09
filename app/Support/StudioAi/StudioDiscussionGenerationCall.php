<?php

namespace App\Support\StudioAi;

/**
 * What can be known of one request for a discussion without its content: the
 * model that answered, its request id, the HTTP status, how long it took and
 * the tokens it reported — null where it reported none.
 */
final readonly class StudioDiscussionGenerationCall
{
    public function __construct(
        public string $model,
        public int $latencyMs,
        public ?string $requestId = null,
        public ?int $httpStatus = null,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?int $totalTokens = null,
        // Kept through and(): how many requests the call is, and how many of them reported no tokens —
        // a total of the others is never read as a whole one. Null: this one request's own.
        public int $requests = 1,
        public ?int $withoutUsage = null,
    ) {}

    /** How many of its requests reported no input or output tokens. */
    public function requestsWithoutUsage(): int
    {
        return $this->withoutUsage ?? ($this->inputTokens === null || $this->outputTokens === null ? 1 : 0);
    }

    /**
     * Two requests of one generation as one: the first's model and request
     * id, the time and the tokens of both, the last one's HTTP status — none
     * when the last one got no answer.
     */
    public function and(self $next): self
    {
        $sum = fn (?int $a, ?int $b): ?int => $a === null && $b === null ? null : (int) $a + (int) $b;

        return new self(
            $this->model,
            $this->latencyMs + $next->latencyMs,
            $this->requestId ?? $next->requestId,
            $next->httpStatus,
            $sum($this->inputTokens, $next->inputTokens),
            $sum($this->outputTokens, $next->outputTokens),
            $sum($this->totalTokens, $next->totalTokens),
            $this->requests + $next->requests,
            $this->requestsWithoutUsage() + $next->requestsWithoutUsage(),
        );
    }

    /**
     * The call as a log line may carry it: never a comment, the instructions or
     * the key.
     *
     * @return array{model: string, latency_ms: int, provider_request_id: string|null, http_status: int|null, input_tokens: int|null, output_tokens: int|null, total_tokens: int|null}
     */
    public function logContext(): array
    {
        return [
            'model' => $this->model,
            'latency_ms' => $this->latencyMs,
            'provider_request_id' => $this->requestId,
            'http_status' => $this->httpStatus,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
        ];
    }

    /**
     * As a generation's row keeps it.
     *
     * @return array{model: string, request_id: string|null, input_tokens: int|null, output_tokens: int|null, total_tokens: int|null, latency_ms: int}
     */
    public function attributes(): array
    {
        return [
            'model' => mb_substr($this->model, 0, 128),
            'request_id' => $this->requestId !== null ? mb_substr($this->requestId, 0, 255) : null,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
            'latency_ms' => $this->latencyMs,
        ];
    }
}
