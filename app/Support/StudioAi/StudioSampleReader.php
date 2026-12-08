<?php

namespace App\Support\StudioAi;

/**
 * Reads one piece of a file given to the sample library into the writing
 * samples it holds, labelled.
 *
 * One implementation, OpenAiStudioSampleReader. The contract is here so the
 * page, the request and the job ask the same question — is reading
 * configured? — and so tests can stand in for the provider.
 */
interface StudioSampleReader
{
    /**
     * Whether reading is switched on and has everything a request needs.
     * Asked before anything is queued; never sends anything.
     */
    public function isConfigured(): bool;

    /**
     * One request, at most, and never a retry.
     *
     * @throws StudioSampleReadFailedException with the reason, and the call's metadata when one was made
     */
    public function read(StudioSamplePiece $piece): StudioSampleReadResult;
}
