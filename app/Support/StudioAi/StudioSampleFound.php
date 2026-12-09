<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;

/**
 * One writing sample the model found in a piece, checked: its place in the
 * model's list, its kind, its text exactly as written, the sample it answers
 * by that place when it is a reply to one in the same list, its language and
 * its labels — each only from StudioSampleLabels.
 */
final readonly class StudioSampleFound
{
    /**
     * @param  list<string>  $intents
     * @param  list<string>  $abouts
     * @param  list<string>  $forms
     * @param  list<string>  $tones
     */
    public function __construct(
        public int $index,
        public StudioSampleKind $kind,
        public string $text,
        public ?int $replyTo,
        public string $language,
        public array $intents,
        public array $abouts,
        public array $forms,
        public array $tones,
    ) {}
}
