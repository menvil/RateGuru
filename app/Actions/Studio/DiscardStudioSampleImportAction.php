<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportStatus;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleFileStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Discard on an import: nothing of it joins the library. Its samples are
 * deleted, and it becomes Discarded, with when it was decided.
 *
 * An import ready to review may be discarded, and so may one that failed —
 * to clear it from the list — or one waiting or reading far longer than any
 * live one could (StudioSampleImport::isStale()); a piece of it read late
 * then keeps nothing. One still being read, or already decided, may not.
 *
 * In one transaction, in the project's locking order: the administrator's
 * row — who may still manage Content Studio — then the import. Its stored
 * file, if any is left, is deleted after the commit.
 */
final class DiscardStudioSampleImportAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(
        private readonly StudioSampleFileStore $files,
        private readonly DomainLogger $logger,
    ) {}

    /** @throws CannotManageStudioSamplesException when the administrator may not, or the import is gone, being read or decided */
    public function handle(User $admin, int $importId): void
    {
        /** @var array{0: StudioSampleImport, 1: StudioSampleImportStatus, 2: int, 3: string|null} $outcome */
        $outcome = DB::transaction(function () use ($admin, $importId): array {
            $this->lockAdministrator($admin);

            $import = StudioSampleImport::query()->whereKey($importId)->lockForUpdate()->first();

            if ($import === null) {
                throw CannotManageStudioSamplesException::becauseImportIsGone();
            }

            $now = CarbonImmutable::now();

            if (! $import->isDiscardable($now)) {
                throw CannotManageStudioSamplesException::becauseOfItsStatus($import->status);
            }

            $before = $import->status;
            $deleted = StudioSample::query()->where('studio_sample_import_id', $import->id)->delete();
            $path = $import->file_path;

            $import->forceFill([
                'status' => StudioSampleImportStatus::Discarded,
                'decided_at' => $now,
                'file_path' => null,
            ])->save();

            return [$import, $before, $deleted, $path];
        });

        [$import, $before, $deleted, $path] = $outcome;

        $this->files->delete($path);

        $this->logger->info('studio.sample_import.discarded', [
            'import_id' => $import->id,
            'admin_id' => $admin->getKey(),
            'status' => $import->status->value,
            'previous_status' => $before->value,
            'deleted_count' => $deleted,
            'reason' => 'administrator',
        ]);
    }
}
