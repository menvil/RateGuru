<?php

namespace App\Support\StudioAi;

/**
 * Writes a plan's post from its photo — or a video's frames — in one
 * request: the analysis of the media for the editors, with what a visitor
 * notices, and the post's title and description options, one on each slot
 * the brief gives (docs/architecture/studio-plans.md, "Post text
 * suggestions").
 */
interface StudioPostWriter
{
    /** Whether a request can be made at all: switched on, with its key and settings. */
    public function isConfigured(): bool;

    /**
     * @param  float|null  $timeout  seconds the request may take, when less than configured; never below one second
     *
     * @throws StudioImageAnalysisFailedException when nothing usable came back, with the reason and, once a request was made, the call's metadata
     */
    public function write(StudioPostBrief $brief, ?float $timeout = null): StudioPostDraft;
}
