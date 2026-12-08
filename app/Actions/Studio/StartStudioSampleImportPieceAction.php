<?php

namespace App\Actions\Studio;

use App\Enums\StudioSampleImportStatus;
use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use Carbon\CarbonImmutable;

/**
 * A worker claims a part of an import before doing anything else with it:
 * the import's first part claimed turns Queued into Reading, in one
 * statement, and a part goes on only while its import is Reading under that
 * attempt id with that part the one to read now (`current_part`). A job of
 * an import that failed, was discarded or replaced, of a part read already —
 * a job delivered twice — or of an import gone claims nothing, and so sends
 * nothing. Every claim is the import's latest progress (`updated_at`), which
 * its staleness is measured from; the first `started_at` stays as it was.
 */
final class StartStudioSampleImportPieceAction
{
    public function __construct(private readonly DomainLogger $logger) {}

    /** @return StudioSampleImport|null the import, reading this part; null when there was nothing to claim */
    public function handle(int $importId, string $attemptId, string $part): ?StudioSampleImport
    {
        $now = CarbonImmutable::now();
        $claim = fn (StudioSampleImportStatus $status) => StudioSampleImport::query()
            ->whereKey($importId)
            ->where('attempt_id', $attemptId)
            ->where('current_part', $part)
            ->where('status', $status->value);

        $first = $claim(StudioSampleImportStatus::Queued)->update([
            'status' => StudioSampleImportStatus::Reading->value,
            'started_at' => $now,
        ]) === 1;

        // A later part claimed is progress too: the import is not stalled while
        // it waits for the provider, however long the part waited on the queue.
        if (! $first) {
            $claim(StudioSampleImportStatus::Reading)->update(['updated_at' => $now]);
        }

        $import = StudioSampleImport::query()->whereKey($importId)->where('attempt_id', $attemptId)->first();

        if ($import === null || $import->status !== StudioSampleImportStatus::Reading || $import->current_part !== $part) {
            $this->logger->info('studio.sample_import.piece_skipped', [
                'import_id' => $importId,
                'attempt_id' => $attemptId,
                'part' => $part,
                'status' => $import?->status->value,
                'reason' => 'not_claimed',
            ]);

            return null;
        }

        $this->logger->info('studio.sample_import.started', [
            'import_id' => $import->id,
            'attempt_id' => $attemptId,
            'part' => $part,
            'pieces_total' => $import->pieces_total,
            'first' => $first,
        ]);

        return $import;
    }
}
