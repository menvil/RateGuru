<?php

namespace App\Support\StudioAi;

use App\Support\Urls\ApiBaseUrl;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * One request to OpenAI's Responses API, as the generation's two requests —
 * the post from its photo, and the thread — make it: the key from
 * configuration, given to nothing but the Authorization header; no retry
 * and no redirect — a retry can silently double a paid call, and a redirect
 * would carry the bearer token somewhere nobody configured.
 *
 * The answer is the one `output_text` of a completed response, decoded as a
 * JSON object; nothing is recovered from prose or Markdown fences. Whatever
 * went wrong is a fixed reason — the same values both generation error
 * enums have — and the call's safe metadata; the response body and the HTTP
 * client's exception, whose trace holds the request, are dropped.
 */
final class StudioResponsesApi
{
    /** Whether the Content Studio integration is switched on with a key and a base URL that may carry it. */
    public function isConfigured(): bool
    {
        return config('content_studio.image_analysis.enabled') === true
            && $this->apiKey() !== null
            && $this->endpoint() !== null;
    }

    /**
     * @param  array<string, mixed>  $body  the request, its model among it
     */
    public function send(array $body, float $connectTimeout, float $timeout): StudioResponsesOutcome
    {
        $model = is_string($body['model'] ?? null) ? $body['model'] : '';
        $apiKey = $this->apiKey();
        $endpoint = $this->endpoint();

        if (! $this->isConfigured() || $apiKey === null || $endpoint === null) {
            return new StudioResponsesOutcome(null, 'not_configured', $model, 0);
        }

        $started = hrtime(true);

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($endpoint, $body);
        } catch (HttpClientException|TransferException $exception) {
            $message = $exception->getMessage();
            $timedOut = str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false;

            return new StudioResponsesOutcome(null, $timedOut ? 'provider_timeout' : 'provider_unavailable', $model, self::elapsedMs($started));
        }

        $latencyMs = self::elapsedMs($started);
        $status = $response->status();
        $headerRequestId = self::text($response->header('x-request-id'));

        if (! $response->successful()) {
            return new StudioResponsesOutcome(null, self::errorForStatus($status), $model, $latencyMs, $headerRequestId, $status);
        }

        try {
            $document = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $document = null;
        }

        if (! is_array($document)) {
            return new StudioResponsesOutcome(null, 'invalid_provider_response', $model, $latencyMs, $headerRequestId, $status);
        }

        // Whatever else is wrong with the response, its id and usage are
        // kept: the tokens were spent either way.
        $usage = is_array($document['usage'] ?? null) ? $document['usage'] : [];
        $answer = self::answerFrom($document);

        return new StudioResponsesOutcome(
            is_array($answer) ? $answer : null,
            is_string($answer) ? $answer : null,
            self::text($document['model'] ?? null) ?? $model,
            $latencyMs,
            self::text($document['id'] ?? null) ?? $headerRequestId,
            $status,
            self::tokens($usage, 'input_tokens'),
            self::tokens($usage, 'output_tokens'),
            self::tokens($usage, 'total_tokens'),
        );
    }

    /**
     * The answer in a completed response: the one `output_text` among its
     * output items — a response may hold reasoning before the message, and
     * a message several parts — decoded as a JSON object. No text, more than
     * one, or a refusal is no usable answer; neither is a response that is
     * incomplete or failed.
     *
     * @param  array<mixed>  $document
     * @return array<mixed>|string the answer, or why there is none
     */
    private static function answerFrom(array $document): array|string
    {
        if (($document['status'] ?? null) !== 'completed') {
            return 'invalid_provider_response';
        }

        $output = $document['output'] ?? null;

        if (! is_array($output) || ! array_is_list($output)) {
            return 'invalid_provider_response';
        }

        $texts = [];
        $refused = false;

        foreach ($output as $entry) {
            if (! is_array($entry) || ($entry['type'] ?? null) !== 'message' || ! is_array($entry['content'] ?? null)) {
                continue;
            }

            foreach ($entry['content'] as $part) {
                $type = is_array($part) ? ($part['type'] ?? null) : null;

                if ($type === 'refusal') {
                    $refused = true;
                } elseif ($type === 'output_text') {
                    $texts[] = $part['text'] ?? null;
                }
            }
        }

        if ($refused) {
            return 'provider_refused';
        }

        if (count($texts) !== 1 || ! is_string($texts[0])) {
            return 'invalid_provider_response';
        }

        try {
            $answer = json_decode($texts[0], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'invalid_provider_response';
        }

        return is_array($answer) && ! array_is_list($answer) ? $answer : 'invalid_provider_response';
    }

    private static function errorForStatus(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => 'authentication_failed',
            $status === 429 => 'rate_limited',
            $status === 408, $status === 504 => 'provider_timeout',
            $status >= 400 && $status < 500 => 'provider_rejected',
            default => 'provider_unavailable',
        };
    }

    private static function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    /** @param  array<mixed>  $usage */
    private static function tokens(array $usage, string $key): ?int
    {
        $value = $usage[$key] ?? null;

        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    // Each setting is read on its own, never a section as an array, so
    // nothing but the Authorization header is ever handed the key.

    private function apiKey(): ?string
    {
        return self::text(config('content_studio.image_analysis.api_key'));
    }

    private function endpoint(): ?string
    {
        $baseUrl = self::text(config('content_studio.image_analysis.base_url'));

        if ($baseUrl === null || ! ApiBaseUrl::carriesKeySafely($baseUrl)) {
            return null;
        }

        return rtrim($baseUrl, '/').'/responses';
    }
}
