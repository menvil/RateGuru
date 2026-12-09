<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleImportError;
use App\Support\Urls\ApiBaseUrl;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;

/**
 * Reads one piece of a file given to the sample library with OpenAI's
 * Responses API: one ordinary, synchronous request carrying the instructions,
 * a line about the file, and the piece — its text, or a screenshot as a
 * base64 data URL, never a link to it.
 *
 * The same Content Studio integration as photo analysis — its key, model,
 * base URL and switch (content_studio.image_analysis) — with the settings
 * particular to reading samples beside it (content_studio.sample_library).
 * The same recipe as the generation's requests (StudioResponsesApi), and
 * nothing shared with them.
 *
 * Whatever the file is — any site's JSON, HTML, a CSV with any columns, text
 * or a screenshot — it goes to the model as it is: there is no code of any
 * site's own, and nothing is filtered on the administrator's behalf. The
 * model drops only what is not a person's writing.
 *
 * Each request is stateless — `store` is false, with no conversation,
 * previous response, tool or web search. The answer is required as strict
 * Structured Output against StudioSampleAnswer::schema(), read from the one
 * `output_text` of a completed response and decoded as JSON; nothing is
 * recovered from prose or Markdown fences, and an answer that is no list of
 * samples is refused whole.
 *
 * No retries and no redirects: a retry can silently double a paid call, and
 * a redirect from the API would carry the bearer token somewhere nobody
 * configured. The key is read from configuration and given to nothing but
 * the Authorization header; failures are reported as a
 * StudioSampleImportError and the call's safe metadata, the response body
 * and the HTTP client's exception dropped.
 */
final class OpenAiStudioSampleReader implements StudioSampleReader
{
    private const SCHEMA_NAME = 'studio_samples';

    private const INSTRUCTIONS = <<<'TEXT'
        You extract writing samples from a file a site administrator uploaded. The file may be anything: JSON from any site or tool, HTML, CSV with any columns, plain text, or a screenshot. Find every post title, post description, comment and reply written by people, and nothing else: no usernames, links, metadata, navigation, ads, or bot and moderator notices, and no deleted or removed placeholders.

        For each sample:
        - kind: title, description, comment or reply.
        - text: exactly as written, with emoji, casing and typos kept.
        - reply_to: for a reply, the index (0-based, in your list) of the sample it answers when it is in your list; otherwise -1.
        - language: the ISO 639-1 code of the text.
        - intent, about, form, tone: every label that fits, from these lists only.
          intent: {intents}
          about: {abouts}
          form: {forms}
          tone: {tones}
        TEXT;

    /** The instructions, the label lists filled in. */
    public static function instructions(): string
    {
        return strtr(self::INSTRUCTIONS, [
            '{intents}' => implode(', ', StudioSampleLabels::INTENTS),
            '{abouts}' => implode(', ', StudioSampleLabels::ABOUTS),
            '{forms}' => implode(', ', StudioSampleLabels::FORMS),
            '{tones}' => implode(', ', StudioSampleLabels::TONES),
        ]);
    }

    public function isConfigured(): bool
    {
        return config('content_studio.image_analysis.enabled') === true
            && $this->apiKey() !== null
            && $this->model() !== null
            && $this->endpoint() !== null
            && $this->seconds('connect_timeout') !== null
            && $this->seconds('timeout') !== null
            && $this->maxOutputTokens() !== null;
    }

    public function read(StudioSamplePiece $piece): StudioSampleReadResult
    {
        $apiKey = $this->apiKey();
        $model = $this->model();
        $endpoint = $this->endpoint();
        $connectTimeout = $this->seconds('connect_timeout');
        $timeout = $this->seconds('timeout');
        $maxOutputTokens = $this->maxOutputTokens();

        if (config('content_studio.image_analysis.enabled') !== true || $apiKey === null || $model === null
            || $endpoint === null || $connectTimeout === null || $timeout === null || $maxOutputTokens === null) {
            throw new StudioSampleReadFailedException(StudioSampleImportError::NotConfigured);
        }

        $started = hrtime(true);

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($endpoint, $this->body($piece, $model, $maxOutputTokens));
        } catch (HttpClientException|TransferException $exception) {
            $error = $this->isTimeout($exception->getMessage())
                ? StudioSampleImportError::ProviderTimeout
                : StudioSampleImportError::ProviderUnavailable;

            throw new StudioSampleReadFailedException($error, new StudioSampleReadCall($model, $this->elapsedMs($started)));
        }

        $latencyMs = $this->elapsedMs($started);
        $status = $response->status();
        $headerRequestId = $this->headerRequestId($response);

        if (! $response->successful()) {
            throw new StudioSampleReadFailedException(
                $this->errorForStatus($status),
                new StudioSampleReadCall($model, $latencyMs, $headerRequestId, $status),
            );
        }

        try {
            $document = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $document = null;
        }

        if (! is_array($document)) {
            throw new StudioSampleReadFailedException(
                StudioSampleImportError::InvalidProviderResponse,
                new StudioSampleReadCall($model, $latencyMs, $headerRequestId, $status),
            );
        }

        // Whatever else is wrong with the response, its id and usage are
        // kept: the tokens were spent either way.
        $usage = is_array($document['usage'] ?? null) ? $document['usage'] : [];
        $call = new StudioSampleReadCall(
            $this->stringOrNull($document['model'] ?? null) ?? $model,
            $latencyMs,
            $this->stringOrNull($document['id'] ?? null) ?? $headerRequestId,
            $status,
            $this->tokens($usage, 'input_tokens'),
            $this->tokens($usage, 'output_tokens'),
            $this->tokens($usage, 'total_tokens'),
        );

        $samples = $this->samplesFrom($document);

        if ($samples instanceof StudioSampleImportError) {
            throw new StudioSampleReadFailedException($samples, $call);
        }

        return new StudioSampleReadResult($samples, $call);
    }

    /** @return array<string, mixed> */
    private function body(StudioSamplePiece $piece, string $model, int $maxOutputTokens): array
    {
        return [
            'model' => $model,
            'store' => false,
            'instructions' => self::instructions(),
            'max_output_tokens' => $maxOutputTokens,
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'input_text', 'text' => $this->aboutThePiece($piece)],
                        $piece->isImage()
                            ? ['type' => 'input_image', 'image_url' => $piece->dataUrl()]
                            : ['type' => 'input_text', 'text' => $piece->content],
                    ],
                ],
            ],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => self::SCHEMA_NAME,
                    'strict' => true,
                    'schema' => StudioSampleAnswer::schema(),
                ],
            ],
        ];
    }

    /** What the request says of the piece: only what the server knows of the file. */
    private function aboutThePiece(StudioSamplePiece $piece): string
    {
        if ($piece->isImage()) {
            return "Extract the writing samples from this screenshot ({$piece->mimeType}), named \"{$piece->sourceName}\".";
        }

        $part = $piece->total > 1 ? 'part '.($piece->index + 1).' of '.$piece->total : null;

        if ($piece->isSection()) {
            $part = 'a section of '.($part ?? 'it');
        }

        $about = $part !== null ? "{$piece->mimeType}, {$part}" : $piece->mimeType;

        return "Extract the writing samples from this file ({$about}), named \"{$piece->sourceName}\". Its content follows.";
    }

    /**
     * The samples in a completed response.
     *
     * A response may hold several output items — reasoning before the
     * message, for instance — and a message several content parts, so the
     * one `output_text` is looked for rather than assumed to come first. No
     * text, more than one, or a refusal is not a usable answer; neither is a
     * response that failed, nor one cut short, which is said apart.
     *
     * @param  array<mixed>  $document
     * @return list<StudioSampleFound>|StudioSampleImportError
     */
    private function samplesFrom(array $document): array|StudioSampleImportError
    {
        // Cut short — its output ceiling reached: the part holds more writing
        // than one answer can, and is read in halves instead.
        if (($document['status'] ?? null) === 'incomplete') {
            return StudioSampleImportError::ProviderIncomplete;
        }

        if (($document['status'] ?? null) !== 'completed') {
            return StudioSampleImportError::InvalidProviderResponse;
        }

        $output = $document['output'] ?? null;

        if (! is_array($output) || ! array_is_list($output)) {
            return StudioSampleImportError::InvalidProviderResponse;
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
            return StudioSampleImportError::ProviderRefused;
        }

        if (count($texts) !== 1 || ! is_string($texts[0])) {
            return StudioSampleImportError::InvalidProviderResponse;
        }

        try {
            $answer = json_decode($texts[0], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return StudioSampleImportError::InvalidProviderResponse;
        }

        $samples = is_array($answer) && ! array_is_list($answer) ? StudioSampleAnswer::samples($answer) : null;

        return $samples ?? StudioSampleImportError::InvalidProviderResponse;
    }

    private function errorForStatus(int $status): StudioSampleImportError
    {
        return match (true) {
            $status === 401, $status === 403 => StudioSampleImportError::AuthenticationFailed,
            $status === 429 => StudioSampleImportError::RateLimited,
            $status === 408, $status === 504 => StudioSampleImportError::ProviderTimeout,
            $status >= 400 && $status < 500 => StudioSampleImportError::ProviderRejected,
            default => StudioSampleImportError::ProviderUnavailable,
        };
    }

    /** cURL reports both a connect and a transfer timeout as error 28. */
    private function isTimeout(string $message): bool
    {
        return str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false;
    }

    private function headerRequestId(Response $response): ?string
    {
        return $this->stringOrNull($response->header('x-request-id'));
    }

    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    /** @param  array<mixed>  $usage */
    private function tokens(array $usage, string $key): ?int
    {
        $value = $usage[$key] ?? null;

        return is_int($value) && $value >= 0 ? $value : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    // Each setting is read on its own, never the section as an array, so
    // nothing but the Authorization header is ever handed the key.

    private function apiKey(): ?string
    {
        return $this->stringOrNull(config('content_studio.image_analysis.api_key'));
    }

    private function model(): ?string
    {
        return $this->stringOrNull(config('content_studio.image_analysis.model'));
    }

    private function endpoint(): ?string
    {
        $baseUrl = $this->stringOrNull(config('content_studio.image_analysis.base_url'));

        if ($baseUrl === null || ! ApiBaseUrl::carriesKeySafely($baseUrl)) {
            return null;
        }

        return rtrim($baseUrl, '/').'/responses';
    }

    private function seconds(string $key): ?float
    {
        $value = config("content_studio.sample_library.{$key}");

        return (is_int($value) || is_float($value)) && $value > 0 ? (float) $value : null;
    }

    private function maxOutputTokens(): ?int
    {
        $value = config('content_studio.sample_library.max_output_tokens');

        return is_int($value) && $value > 0 ? $value : null;
    }
}
