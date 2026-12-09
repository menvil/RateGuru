<?php

namespace App\Support\StudioAi;

/**
 * What the post's request came back with, made into what is kept: the
 * analysis of the photo, with what a visitor notices, and the title and
 * description options (StudioPostBrief::options()), with the call that
 * wrote them and the language they were written in.
 */
final readonly class StudioPostDraft
{
    /**
     * @param  list<string>  $titles
     * @param  list<string>  $descriptions
     */
    public function __construct(
        public StudioImageDescription $description,
        public array $titles,
        public array $descriptions,
        public StudioImageAnalysisCall $call,
        public ?string $language = null,
    ) {}
}
