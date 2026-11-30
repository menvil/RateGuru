<?php

namespace App\Services\Media\Classification;

use App\Enums\ContentCategory;
use App\Support\Urls\ApiBaseUrl;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;
use Throwable;

/**
 * OpenAI's moderation endpoint (omni-moderation), which costs nothing. Each
 * frame goes in a request of its own, as a base64 JPEG and never a link, and
 * its `sexual` score is kept as ContentCategory::Sexual.
 *
 * That one score counts nudity and sexual activity alike, and it leans to
 * flagging lingerie. On the project's labelled set it caught 95% of NSFW
 * from 0.90 up, while flagging 62% of implied nudity: the line is drawn on it
 * by a high threshold, not by the category.
 *
 * A video's score is its second-highest frame's, so one noisy frame never
 * makes it NSFW; each frame's score is kept as well. The provider's answer is
 * kept trimmed: the model that answered and, per frame, its sexual scores
 * and whether it flagged the frame.
 *
 * Its own key (media.classification.openai), apart from Translation AI's and
 * Content Studio's. No redirects: one would carry the key somewhere nobody
 * configured. A 429 or a 5xx is asked again, twice at most — the endpoint is
 * free, so a retry doubles no bill — and any other failure ends the answer.
 * A failure names no file and holds no key: the response body and the HTTP
 * client's exception, whose trace holds the request, are dropped.
 */
final class OpenAiModerationClassifier implements MediaContentClassifier
{
    /** Milliseconds before each retry of a 429 or a 5xx. */
    private const array RETRY_BACKOFF_MS = [1000, 3000];

    private const array RETRIED_STATUSES = [429, 500, 502, 503, 504];

    public function name(): string
    {
        return 'openai-moderation';
    }

    public function modelVersion(): ?string
    {
        return self::text(config('media.classification.openai.model'));
    }

    public function isConfigured(): bool
    {
        return self::text(config('media.classification.openai.api_key')) !== null
            && $this->modelVersion() !== null
            && $this->endpoint() !== null
            && self::seconds('connect_timeout') !== null
            && self::seconds('timeout') !== null
            && self::seconds('total_timeout') !== null;
    }

    public function classify(ClassificationInput $input): ClassificationResult
    {
        if (! $this->isConfigured()) {
            throw new MediaClassificationFailedException('OpenAI moderation is not configured.');
        }

        if ($input->frames === []) {
            throw new MediaClassificationFailedException('OpenAI moderation was shown no frame.');
        }

        $started = hrtime(true);
        $model = null;
        $frameScores = [];
        $answers = [];

        foreach ($input->frames as $frame) {
            // A video's thirty frames, each up to its own timeout, would
            // outlast the job: past the whole answer's time no frame is asked.
            if (hrtime(true) - $started > (int) self::seconds('total_timeout') * 1_000_000_000) {
                throw new MediaClassificationFailedException('OpenAI moderation took too long to answer every frame.');
            }

            [$scores, $answeredBy, $flagged] = $this->ask($frame);
            $model ??= $answeredBy;
            $frameScores[] = ['at_ms' => $frame->atMs, 'scores' => [ContentCategory::Sexual->value => $scores['sexual']]];
            $answers[] = ['at_ms' => $frame->atMs, 'flagged' => $flagged] + array_map(fn (float $score): float => round($score, 4), $scores);
        }

        $sexual = array_map(fn (array $frame): float => $frame['scores'][ContentCategory::Sexual->value], $frameScores);
        rsort($sexual);

        return new ClassificationResult(
            scores: [ContentCategory::Sexual->value => count($sexual) > 1 ? $sexual[1] : $sexual[0]],
            frameScores: count($frameScores) > 1 ? $frameScores : [],
            raw: ['model' => $model ?? $this->modelVersion(), 'frames' => $answers],
            latencyMs: (int) intdiv((int) (hrtime(true) - $started), 1_000_000),
            costMicroUsd: 0,
        );
    }

    /**
     * One frame's answer: its sexual scores, the model that gave them, and
     * whether OpenAI flagged it.
     *
     * @return array{0: array{sexual: float, "sexual/minors": float}, 1: string|null, 2: bool}
     */
    private function ask(ClassificationFrame $frame): array
    {
        $bytes = is_file($frame->path) ? @file_get_contents($frame->path) : false;

        if (! is_string($bytes) || $bytes === '') {
            throw new MediaClassificationFailedException('OpenAI moderation could not read a frame it was to be shown.');
        }

        try {
            $response = Http::withToken((string) self::text(config('media.classification.openai.api_key')))
                ->acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout((int) self::seconds('connect_timeout'))
                ->timeout((int) self::seconds('timeout'))
                ->retry(self::RETRY_BACKOFF_MS, when: fn (Throwable $exception): bool => $exception instanceof RequestException
                    && in_array($exception->response->status(), self::RETRIED_STATUSES, true), throw: false)
                ->post((string) $this->endpoint(), [
                    'model' => $this->modelVersion(),
                    'input' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($bytes)]]],
                ]);
        } catch (HttpClientException|TransferException) {
            throw new MediaClassificationFailedException('OpenAI moderation could not be reached.');
        }

        if (! $response->successful()) {
            throw new MediaClassificationFailedException("OpenAI moderation answered HTTP {$response->status()}.");
        }

        return self::answer($response);
    }

    /** @return array{0: array{sexual: float, "sexual/minors": float}, 1: string|null, 2: bool} */
    private static function answer(Response $response): array
    {
        try {
            $document = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $document = null;
        }

        $result = is_array($document) && is_array($document['results'] ?? null) ? ($document['results'][0] ?? null) : null;
        $scores = is_array($result) && is_array($result['category_scores'] ?? null) ? $result['category_scores'] : null;
        $sexual = $scores['sexual'] ?? null;

        if ((! is_int($sexual) && ! is_float($sexual)) || ! is_finite((float) $sexual)) {
            throw new MediaClassificationFailedException('OpenAI moderation answered without a sexual score.');
        }

        $minors = $scores['sexual/minors'] ?? 0.0;

        return [
            [
                'sexual' => max(0.0, min(1.0, (float) $sexual)),
                'sexual/minors' => is_int($minors) || is_float($minors) ? max(0.0, min(1.0, (float) $minors)) : 0.0,
            ],
            self::text($document['model'] ?? null),
            ($result['flagged'] ?? false) === true,
        ];
    }

    private function endpoint(): ?string
    {
        $base = self::text(config('media.classification.openai.base_url'));

        return $base !== null && ApiBaseUrl::carriesKeySafely($base) ? rtrim($base, '/').'/moderations' : null;
    }

    private static function seconds(string $key): ?int
    {
        $value = config("media.classification.openai.{$key}");

        return is_int($value) && $value > 0 ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
