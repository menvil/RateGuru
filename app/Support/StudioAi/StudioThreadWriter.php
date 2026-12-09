<?php

namespace App\Support\StudioAi;

/**
 * Writes the words of a thread's comments, one for each slot the brief
 * gives (docs/architecture/studio-plans.md, "Discussion generation") — nothing else:
 * who writes each, when, and how it is typed are the code's.
 */
interface StudioThreadWriter
{
    /** Whether a request can be made at all: switched on, with its key and settings. */
    public function isConfigured(): bool;

    /** The most comments one thread has. */
    public function maxNodes(): int;

    /**
     * @param  float|null  $timeout  seconds the request may take, when less than configured; never below one second
     *
     * @throws StudioDiscussionGenerationFailedException when nothing usable came back, with the reason and, once a request was made, the call's metadata
     */
    public function write(StudioThreadBrief $brief, ?float $timeout = null): StudioThreadWriting;
}
