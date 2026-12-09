<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Exceptions\Studio\CannotRequestStudioSampleImportException;
use App\Jobs\Studio\ReadStudioSampleImportPieceJob;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\StudioAi\StudioSampleFileStore;
use App\Support\StudioAi\StudioSamplePieces;
use App\Support\StudioAi\StudioSampleReader;
use App\Support\StudioAi\StudioSampleUnreadableException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A file — or pasted text — is to be read into the sample library. Nothing
 * is sent from here: the file is cut into pieces (StudioSamplePieces) by its
 * format's budget, stored on the private disk for the jobs to read, and one
 * import is queued with the job of its first piece
 * (ReadStudioSampleImportPieceJob), dispatched after the commit. Each part
 * read queues the next (CompleteStudioSampleImportPieceAction), so an import
 * has one job on the queue at a time, and whatever else the queue carries —
 * Content Studio's actions among it — goes on between them.
 *
 * In one transaction, in the project's locking order: the administrator's
 * row — who may still manage Content Studio — then the new import. A file
 * that is empty, or holds nothing once cut, is refused before anything is
 * stored; a file stored for an import that was then not written is deleted
 * again.
 *
 * The import keeps the size the file was cut with, so every job cuts the
 * stored file again into the very same pieces and reads its own part.
 */
final class RequestStudioSampleImportAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(
        private readonly StudioSampleReader $reader,
        private readonly StudioSampleFileStore $files,
        private readonly FailStudioSampleImportAction $fail,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @throws CannotManageStudioSamplesException when the administrator may not manage Content Studio
     * @throws CannotRequestStudioSampleImportException when reading is not configured, or the file holds nothing that can be read
     */
    public function handle(User $admin, StudioSampleFile $file): StudioSampleImport
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioSamplesException::becauseUserIsNotAllowed();
        }

        if (! $this->reader->isConfigured()) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::NotConfigured);
        }

        $pieceBytes = StudioSamplePieces::budgetFor($file);

        try {
            $pieces = count(StudioSamplePieces::cut($file, $pieceBytes));
        } catch (StudioSampleUnreadableException) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::UnreadableFile);
        }

        if ($pieces === 0) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::EmptyFile);
        }

        $path = $this->files->put($file);

        if ($path === null) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::UnexpectedFailure);
        }

        try {
            $import = DB::transaction(function () use ($admin, $file, $path, $pieces, $pieceBytes): StudioSampleImport {
                $this->lockAdministrator($admin);

                $import = new StudioSampleImport;
                $import->forceFill([
                    'created_by_user_id' => $admin->getKey(),
                    'source_name' => $file->name,
                    'source_mime' => $file->mimeType,
                    'file_path' => $path,
                    'status' => StudioSampleImportStatus::Queued,
                    'attempt_id' => (string) Str::uuid(),
                    'pieces_total' => $pieces,
                    'pieces_done' => 0,
                    'piece_bytes' => $pieceBytes,
                    'current_part' => '0',
                    'requested_at' => CarbonImmutable::now(),
                ])->save();

                return $import;
            });
        } catch (Throwable $exception) {
            $this->files->delete($path);

            throw $exception;
        }

        $this->logger->info('studio.sample_import.requested', [
            'import_id' => $import->id,
            'attempt_id' => $import->attempt_id,
            'source_mime' => $import->source_mime,
            'byte_size' => strlen($file->bytes),
            'pieces_total' => $pieces,
            'piece_bytes' => $pieceBytes,
        ]);

        try {
            ReadStudioSampleImportPieceJob::dispatch($import->id, $import->attempt_id, '0')->afterCommit();
        } catch (Throwable $exception) {
            report($exception);

            // The queue could not take the job — or, run inline, it failed
            // and has already said so. Either way the import ends here, and
            // uploading the file again is the administrator's choice.
            $this->fail->handle($import->id, $import->attempt_id, StudioSampleImportError::UnexpectedFailure);
        }

        return $import->refresh();
    }
}
