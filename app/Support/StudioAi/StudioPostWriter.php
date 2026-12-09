<?php

namespace App\Support\StudioAi;

/**
 * Writes a plan's post from its photo, in one request: the analysis of the
 * photo for the editors, with what a visitor notices, and the post's title
 * and description options, one on each slot the brief gives
 * (docs/architecture/studio-plans.md, "Post text suggestions").
 */
interface StudioPostWriter
{
    /** Whether a request can be made at all: switched on, with its key and settings. */
    public function isConfigured(): bool;

    /**
     * @throws StudioImageAnalysisFailedException when nothing usable came back, with the reason and, once a request was made, the call's metadata
     */
    public function write(StudioPostBrief $brief): StudioPostDraft;
}
