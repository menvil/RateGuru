<?php

namespace App\Actions\Studio;

use App\Enums\StudioSampleImportStatus;
use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use Carbon\CarbonImmutable;

/**
 * A worker claims a piece of an import before doing anything else with it:
 * the first piece claimed turns Queued into Reading, in one statement, and
 * every piece goes on only while its import is still Reading under that
 * attempt id. A job of an import that failed, was discarded or replaced —
 * or whose import is gone — claims nothing, and so sends nothing.
 */
final class StartStudioSampleImportPieceAction
{
    public function __construct(private readonly DomainLogger $logger) {}

    /** @return StudioSampleImport|null the import, reading; null when there was nothing to claim */
    public function handle(int $importId, string $attemptId, int $pieceIndex): ?StudioSampleImport
    {
        $now = CarbonImmutable::now();

        $first = StudioSampleImport::query()
            ->whereKey($importId)
            ->where('attempt_id', $attemptId)
            ->where('status', StudioSampleImportStatus::Queued->value)
            ->update([
                'status' => StudioSampleImportStatus::Reading->value,
                'started_at' => $now,
            ]) === 1;

        $import = StudioSampleImport::query()->whereKey($importId)->where('attempt_id', $attemptId)->first();

        if ($import === null || $import->status !== StudioSampleImportStatus::Reading) {
            $this->logger->info('studio.sample_import.discarded', [
                'import_id' => $importId,
                'attempt_id' => $attemptId,
                'piece' => $pieceIndex,
                'status' => $import?->status->value,
                'reason' => 'not_claimed',
            ]);

            return null;
        }

        $this->logger->info('studio.sample_import.started', [
            'import_id' => $import->id,
            'attempt_id' => $attemptId,
            'piece' => $pieceIndex,
            'pieces_total' => $import->pieces_total,
            'first' => $first,
        ]);

        return $import;
    }
}
