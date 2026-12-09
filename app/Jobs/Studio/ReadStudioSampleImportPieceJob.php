<?php

namespace App\Jobs\Studio;

use App\Actions\Studio\CompleteStudioSampleImportPieceAction;
use App\Actions\Studio\FailStudioSampleImportAction;
use App\Actions\Studio\SplitStudioSampleImportPieceAction;
use App\Actions\Studio\StartStudioSampleImportPieceAction;
use App\Enums\StudioSampleImportError;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\StudioAi\StudioSampleFileStore;
use App\Support\StudioAi\StudioSamplePieces;
use App\Support\StudioAi\StudioSampleReader;
use App\Support\StudioAi\StudioSampleReadFailedException;
use App\Support\StudioAi\StudioSampleUnreadableException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Reads one part of a file given to the sample library — a piece, or a half
 * of one — with one request to OpenAI, at most, through StudioSampleReader.
 * An import's parts are read one after another: each job queues the next
 * once its part is kept (CompleteStudioSampleImportPieceAction), so an import
 * has one job on the queue at a time and other work interleaves with it.
 *
 * It carries only the import's id, its attempt id and the part's name (`3`,
 * `3.1`) — no file, no sample and no key — and its timings nest as discussion
 * generation's do: the provider's 70 s inside this job's 80 s, inside the
 * Redis queue's 90 s retry_after. It is never retried: a retry may be a
 * second paid call.
 *
 * It claims its part first (StartStudioSampleImportPieceAction) and sends
 * nothing unless the import is still being read under that attempt id, at
 * that part, and reading is still configured; then it reads the stored file,
 * cuts it again with the size the import keeps, and sends its own part. No
 * transaction is open while it waits for the provider. An answer cut short or
 * too slow to come reads the part in halves
 * (SplitStudioSampleImportPieceAction); any other failure ends the whole
 * import with its reason (FailStudioSampleImportAction).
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
        public readonly string $part,
    ) {}

    public function handle(
        StartStudioSampleImportPieceAction $start,
        StudioSampleFileStore $files,
        StudioSampleReader $reader,
        CompleteStudioSampleImportPieceAction $complete,
        SplitStudioSampleImportPieceAction $split,
        FailStudioSampleImportAction $fail,
    ): void {
        $import = $start->handle($this->importId, $this->attemptId, $this->part);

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

        try {
            $pieces = count(StudioSamplePieces::cut($file, $import->piece_bytes));
            $piece = StudioSamplePieces::part($file, $this->part, $import->piece_bytes);
        } catch (StudioSampleUnreadableException) {
            $fail->handle($this->importId, $this->attemptId, StudioSampleImportError::UnreadableFile);

            return;
        }

        // The stored file no longer cuts into the parts it was queued as.
        if ($piece === null || $pieces !== $import->pieces_total) {
            $fail->handle($this->importId, $this->attemptId, StudioSampleImportError::UnexpectedFailure);

            return;
        }

        try {
            $result = $reader->read($piece);
        } catch (StudioSampleReadFailedException $exception) {
            if (in_array($exception->error, [StudioSampleImportError::ProviderIncomplete, StudioSampleImportError::ProviderTimeout], true)) {
                $split->handle($this->importId, $this->attemptId, $piece, $exception->error, $exception->call);
            } else {
                $fail->handle($this->importId, $this->attemptId, $exception->error, $exception->call);
            }

            return;
        }

        $complete->handle($this->importId, $this->attemptId, $this->part, $result);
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
