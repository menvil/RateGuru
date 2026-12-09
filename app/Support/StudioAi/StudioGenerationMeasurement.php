<?php

namespace App\Support\StudioAi;

use App\Support\Translations\Telemetry\TranslationAiPricing;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * The figures `studio:generation:measure` prints for the posts a dry run
 * wrote (StudioGenerationSample) — compared, not felt:
 *
 * - how many titles, and how many comments, share a run of three words with
 *   another post's (StudioRepetition, the engine's own check, every language
 *   alike): what makes the site read the same from post to post;
 * - the words titles and comments open with most often;
 * - ratings and flagged comments, thread by thread;
 * - refusals and other failures, step by step;
 * - latency and tokens of each step, and a rough cost where
 *   `content_studio.pricing` prices the model that answered.
 */
final class StudioGenerationMeasurement
{
    /** How many openings are listed. */
    public const OPENINGS = 8;

    /** @param  list<StudioGenerationSample>  $samples */
    public function __construct(private readonly array $samples) {}

    /**
     * How many of the texts share a run of three words with a text of
     * another post, and how many there are.
     *
     * @return array{shared: int, total: int}
     */
    public function sharedWithOtherPosts(string $kind): array
    {
        $texts = array_map(fn (StudioGenerationSample $sample): array => $kind === 'titles' ? $sample->titles : $sample->commentTexts(), $this->samples);
        $shared = 0;
        $total = 0;

        foreach ($texts as $index => $own) {
            $theirs = [];

            foreach ($texts as $other => $list) {
                if ($other !== $index) {
                    array_push($theirs, ...$list);
                }
            }

            $others = StudioRepetition::runsOf($theirs);

            foreach ($own as $text) {
                $total++;
                $shared += StudioRepetition::sharesRun($text, $others) ? 1 : 0;
            }
        }

        return ['shared' => $shared, 'total' => $total];
    }

    /**
     * The words the texts open with most often, with how many open so.
     *
     * @return array<string, int>
     */
    public function openings(string $kind): array
    {
        $counts = [];

        foreach ($this->samples as $sample) {
            foreach ($kind === 'titles' ? $sample->titles : $sample->commentTexts() as $text) {
                $word = StudioRepetition::firstWord($text);

                if ($word !== null) {
                    $counts[$word] = ($counts[$word] ?? 0) + 1;
                }
            }
        }

        uksort($counts, fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_slice($counts, 0, self::OPENINGS, true);
    }

    /**
     * Why a step wrote nothing, by step and reason, with how often.
     *
     * @return array<string, int> `post: provider_refused` => 2
     */
    public function failures(): array
    {
        $failures = [];

        foreach ($this->samples as $sample) {
            foreach (['post' => $sample->postError, 'thread' => $sample->threadError] as $step => $error) {
                if ($error !== null) {
                    $failures["{$step}: {$error}"] = ($failures["{$step}: {$error}"] ?? 0) + 1;
                }
            }
        }

        ksort($failures);

        return $failures;
    }

    /** How many steps the model refused, of either step. */
    public function refusals(): int
    {
        return array_sum(array_filter($this->failures(), fn (string $failure): bool => str_ends_with($failure, ': provider_refused'), ARRAY_FILTER_USE_KEY));
    }

    /**
     * What each step's requests took: how many answered, their latency in
     * total and on average, their tokens, and a rough cost — none where a
     * model is not priced or a call reported no tokens.
     *
     * @return array{calls: int, latency_ms: int, average_ms: int, input_tokens: int, output_tokens: int, cost: string|null}
     */
    public function step(string $step): array
    {
        $calls = array_values(array_filter(array_map(
            fn (StudioGenerationSample $sample): StudioImageAnalysisCall|StudioDiscussionGenerationCall|null => $step === 'post' ? $sample->postCall : $sample->threadCall,
            $this->samples,
        )));
        $latency = array_sum(array_map(fn (StudioImageAnalysisCall|StudioDiscussionGenerationCall $call): int => $call->latencyMs, $calls));
        $cost = BigDecimal::zero();
        $priced = $calls !== [];

        foreach ($calls as $call) {
            $price = self::cost($call->model, $call->inputTokens, $call->outputTokens);
            $priced = $priced && $price !== null;
            $cost = $price !== null ? $cost->plus($price) : $cost;
        }

        return [
            'calls' => count($calls),
            'latency_ms' => $latency,
            'average_ms' => $calls === [] ? 0 : intdiv($latency, count($calls)),
            'input_tokens' => array_sum(array_map(fn (StudioImageAnalysisCall|StudioDiscussionGenerationCall $call): int => (int) $call->inputTokens, $calls)),
            'output_tokens' => array_sum(array_map(fn (StudioImageAnalysisCall|StudioDiscussionGenerationCall $call): int => (int) $call->outputTokens, $calls)),
            'cost' => $priced ? (string) $cost->toScale(4, RoundingMode::HalfUp) : null,
        ];
    }

    /**
     * A rough cost of one call in USD: its tokens at the rates
     * `content_studio.pricing` gives the model that answered — listed as it
     * is, or as the model a dated snapshot is of. None for a model not
     * priced, or a call that reported no tokens: an unknown cost is not a
     * free call.
     */
    public static function cost(string $model, ?int $inputTokens, ?int $outputTokens): ?BigDecimal
    {
        // Read as an array, never by dot path: a model name has dots in it.
        $pricing = config('content_studio.pricing');
        $models = is_array($pricing) ? $pricing : [];
        $rates = $models[$model] ?? $models[TranslationAiPricing::snapshotOf($model) ?? ''] ?? null;

        if (! is_array($rates) || $inputTokens === null || $outputTokens === null) {
            return null;
        }

        try {
            return BigDecimal::of($inputTokens)->multipliedBy(BigDecimal::of((string) ($rates['input'] ?? '')))
                ->plus(BigDecimal::of($outputTokens)->multipliedBy(BigDecimal::of((string) ($rates['output'] ?? ''))))
                ->dividedBy(1_000_000, 12, RoundingMode::HalfUp);
        } catch (MathException) {
            return null;
        }
    }
}
