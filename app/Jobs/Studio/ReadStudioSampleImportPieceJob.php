<?php

namespace App\Jobs\Studio;

use App\Actions\Studio\CompleteStudioSampleImportPieceAction;
use App\Actions\Studio\FailStudioSampleImportAction;
use App\Actions\Studio\StartStudioSampleImportPieceAction;
use App\Enums\StudioSampleImportError;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\StudioAi\StudioSampleFileStore;
use App\Support\StudioAi\StudioSamplePieces;
use App\Support\StudioAi\StudioSampleReader;
use App\Support\StudioAi\StudioSampleReadFailedException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads one piece of a file given to the sample library: one request to
 * OpenAI, at most, through StudioSampleReader. A file is as many jobs as it
 * has pieces, so even a long listing never runs one job past the worker's
 * window.
 *
 * It carries only the import's id, its attempt id, the piece's place and the
 * size the file was cut with — no file, no sample and no key — and its
 * timings nest as discussion generation's do: the provider's 70 s inside
 * this job's 80 s, inside the Redis queue's 90 s retry_after. It is never
 * retried: a retry may be a second paid call, and uploading the file again is
 * the administrator's choice.
 *
 * It claims its import first (StartStudioSampleImportPieceAction) and sends
 * nothing unless the import is still being read under that attempt id and
 * reading is still configured; then it reads the stored file, cuts it again
 * into the same pieces and sends its own. No transaction is open while it
 * waits for the provider. What comes back is kept through
 * CompleteStudioSampleImportPieceAction; a failure ends the whole import with
 * its reason (FailStudioSampleImportAction).
 */
final class ReadStudioSampleImportPieceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $importId,
        public readonly string $attemptId,
        public readonly int $pieceIndex,
        public readonly int $pieceBytes,
    ) {}

    public function handle(
        StartStudioSampleImportPieceAction $start,
        StudioSampleFileStore $files,
        StudioSampleReader $reader,
        CompleteStudioSampleImportPieceAction $complete,
        FailStudioSampleImportAction $fail,
    ): void {
        $import = $start->handle($this->importId, $this->attemptId, $this->pieceIndex);

        if ($import === null) {
            return;
        }

        if (! $reader->isConfigured()) {
            $fail->handle($this->importId, $this->attemptId, StudioSampleImportError::NotConfigured);

            return;
        }

        $bytes = $files->read($import->file_path);
        $file = $bytes !== null ? StudioSampleFile::stored($import, $bytes) : StudioSampleImportError::FileMissing;

        if ($file instanceof StudioSampleImportError) {
            $fail->handle($this->importId, $this->attemptId, $file);

            return;
        }

        $pieces = StudioSamplePieces::cut($file, $this->pieceBytes);
        $piece = $pieces[$this->pieceIndex] ?? null;

        // The stored file no longer cuts into the pieces it was queued as.
        if ($piece === null || count($pieces) !== $import->pieces_total) {
            $fail->handle($this->importId, $this->attemptId, StudioSampleImportError::UnexpectedFailure);

            return;
        }

        try {
            $result = $reader->read($piece);
        } catch (StudioSampleReadFailedException $exception) {
            $fail->handle($this->importId, $this->attemptId, $exception->error, $exception->call);

            return;
        }

        $complete->handle($this->importId, $this->attemptId, $this->pieceIndex, $result);
    }

    /**
     * The job ended without finishing — an exception, a timeout: its import
     * fails, for a fixed reason, so nobody waits for it. Nothing the
     * exception said is kept.
     */
    public function failed(?Throwable $exception = null): void
    {
        app(FailStudioSampleImportAction::class)->handle($this->importId, $this->attemptId, StudioSampleImportError::UnexpectedFailure);
    }
}
