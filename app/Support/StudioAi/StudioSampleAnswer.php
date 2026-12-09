<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;

/**
 * The answer the model gives for a piece of a file — `{samples: [{kind, text,
 * reply_to, language, intent[], about[], form[], tone[]}]}` — as the strict
 * Structured Output schema that asks for it, and as the samples read back
 * from it.
 *
 * Reading back keeps what is a sample and drops what is not: an entry with
 * no text, a text longer than StudioSampleText::MAX_LENGTH, a kind or a label
 * not on its list; a NUL is taken out of a text. A reply keeps the place of
 * the sample it answers only when that sample is in the same list, is kept,
 * and is not itself; a language that is not a language code reads as `und`.
 * An answer that is not a list of samples at all is no answer.
 */
final class StudioSampleAnswer
{
    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $labels = fn (array $values): array => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $values]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['samples'],
            'properties' => [
                'samples' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['kind', 'text', 'reply_to', 'language', 'intent', 'about', 'form', 'tone'],
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => StudioSampleKind::values()],
                            'text' => ['type' => 'string'],
                            'reply_to' => ['type' => 'integer'],
                            'language' => ['type' => 'string'],
                            'intent' => $labels(StudioSampleLabels::INTENTS),
                            'about' => $labels(StudioSampleLabels::ABOUTS),
                            'form' => $labels(StudioSampleLabels::FORMS),
                            'tone' => $labels(StudioSampleLabels::TONES),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The samples of a decoded answer, in its order; null when it holds no
     * list of samples.
     *
     * @param  array<mixed>  $answer
     * @return list<StudioSampleFound>|null
     */
    public static function samples(array $answer): ?array
    {
        $entries = $answer['samples'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries)) {
            return null;
        }

        $kept = [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $kind = is_string($entry['kind'] ?? null) ? StudioSampleKind::tryFrom($entry['kind']) : null;
            // NUL is no writing, and no database column takes it.
            $text = is_string($entry['text'] ?? null) ? trim(str_replace("\0", '', $entry['text'])) : '';

            if ($kind === null || $text === '' || mb_strlen($text) > StudioSampleText::MAX_LENGTH) {
                continue;
            }

            $kept[$index] = [$kind, $text, $entry];
        }

        $samples = [];

        foreach ($kept as $index => [$kind, $text, $entry]) {
            $replyTo = $entry['reply_to'] ?? null;

            $samples[] = new StudioSampleFound(
                index: $index,
                kind: $kind,
                text: $text,
                replyTo: $kind === StudioSampleKind::Reply && is_int($replyTo) && $replyTo !== $index && array_key_exists($replyTo, $kept) ? $replyTo : null,
                language: self::language($entry['language'] ?? null),
                intents: StudioSampleLabels::only('intent', $entry['intent'] ?? null),
                abouts: StudioSampleLabels::only('about', $entry['about'] ?? null),
                forms: StudioSampleLabels::only('form', $entry['form'] ?? null),
                tones: StudioSampleLabels::only('tone', $entry['tone'] ?? null),
            );
        }

        return $samples;
    }

    /** An ISO 639 code, lowercased — `pt-br` kept whole — or `und` for anything else. */
    public static function language(mixed $code): string
    {
        $code = is_string($code) ? strtolower(trim(str_replace('_', '-', $code))) : '';

        return strlen($code) <= 12 && preg_match('/\A[a-z]{2,3}(-[a-z0-9]{2,8})?\z/', $code) === 1 ? $code : 'und';
    }
}
