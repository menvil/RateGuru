<?php

namespace App\Support\StudioAi;

/**
 * What one piece gave: the samples the model found in it, checked
 * (StudioSampleAnswer), and the call that read it.
 */
final readonly class StudioSampleReadResult
{
    /** @param  list<StudioSampleFound>  $samples */
    public function __construct(
        public array $samples,
        public StudioSampleReadCall $call,
    ) {}
}
