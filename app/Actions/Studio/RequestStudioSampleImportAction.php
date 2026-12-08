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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * A file — or pasted text — is to be read into the sample library. Nothing
 * is sent from here: the file is cut into pieces (StudioSamplePieces), stored
 * on the private disk for the jobs to read, and one import is queued with one
 * ReadStudioSampleImportPieceJob per piece, dispatched after the commit.
 *
 * In one transaction, in the project's locking order: the administrator's
 * row — who may still manage Content Studio — then the new import. A file
 * that is empty, or holds nothing once cut, is refused before anything is
 * stored; a file stored for an import that was then not written is deleted
 * again.
 *
 * Each job carries the import's id, its attempt id, the piece's place and the
 * size it was cut with, so every job cuts the stored file again into the very
 * same pieces and reads its own.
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
     * @throws CannotRequestStudioSampleImportException when reading is not configured, or the file holds nothing to read
     */
    public function handle(User $admin, StudioSampleFile $file): StudioSampleImport
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioSamplesException::becauseUserIsNotAllowed();
        }

        if (! $this->reader->isConfigured()) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::NotConfigured);
        }

        $pieceBytes = StudioSamplePieces::pieceBytes();
        $pieces = count(StudioSamplePieces::cut($file, $pieceBytes));

        if ($pieces === 0) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::EmptyFile);
        }

        $path = $this->files->put($file);

        if ($path === null) {
            throw CannotRequestStudioSampleImportException::because(StudioSampleImportError::UnexpectedFailure);
        }

        try {
            $import = DB::transaction(function () use ($admin, $file, $path, $pieces): StudioSampleImport {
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
        ]);

        for ($index = 0; $index < $pieces; $index++) {
            try {
                ReadStudioSampleImportPieceJob::dispatch($import->id, $import->attempt_id, $index, $pieceBytes)->afterCommit();
            } catch (Throwable $exception) {
                report($exception);

                // The queue could not take a job — or, run inline, it failed
                // and has already said so. Either way the import ends here,
                // and uploading the file again is the administrator's choice.
                $this->fail->handle($import->id, $import->attempt_id, StudioSampleImportError::UnexpectedFailure);

                break;
            }
        }

        return $import->refresh();
    }
}
