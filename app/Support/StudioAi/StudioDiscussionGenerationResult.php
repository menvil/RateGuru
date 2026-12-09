<?php

namespace App\Support\StudioAi;

/**
 * What a thread generation came to before it is kept: each slot's text, as
 * its Persona typed it, by slot; the slots whose text the checks still
 * turned down after the second request; and the calls that wrote them, in
 * one. Whether it is a usable proposal is StudioDiscussionProposal's to say,
 * on the plan as it is when it is kept.
 */
final readonly class StudioDiscussionGenerationResult
{
    /**
     * @param  array<string, string>  $texts
     * @param  list<string>  $flagged
     */
    public function __construct(
        public array $texts,
        public StudioDiscussionGenerationCall $call,
        public array $flagged = [],
    ) {}
}
