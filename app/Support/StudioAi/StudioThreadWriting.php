<?php

namespace App\Support\StudioAi;

/**
 * What one request for a thread's words came back with: the text written
 * for each slot, by slot — a slot written twice keeps its first, one never
 * asked for is not one — and the call that wrote them.
 */
final readonly class StudioThreadWriting
{
    /** @param  array<string, string>  $texts */
    public function __construct(
        public array $texts,
        public StudioDiscussionGenerationCall $call,
    ) {}
}
