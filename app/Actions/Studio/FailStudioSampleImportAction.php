<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleFileStore;
use App\Support\StudioAi\StudioSampleReadCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ends an import a part of which could not be read, with the reason — only
 * that import, under that attempt id, and only while it is still waiting or
 * reading; one discarded meanwhile is left as it is. What its other parts
 * gave is deleted with it: a failed import keeps nothing, shows why, and the
 * administrator uploads the file again — split first, when a part was too
 * dense. The stored file is deleted after the commit; the call that failed,
 * when one was made, is added to the import's.
 */
final class FailStudioSampleImportAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(
        private readonly StudioSampleFileStore $files,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @param  StudioSampleReadCall|null  $call  the request that was made, when one was
     * @return bool whether the import was ended now
     */
    public function handle(int $importId, string $attemptId, StudioSampleImportError $error, ?StudioSampleReadCall $call = null): bool
    {
        /** @var array{0: StudioSampleImport, 1: string|null}|null $outcome */
        $outcome = DB::transaction(function () use ($importId, $attemptId, $error, $call): ?array {
            $import = StudioSampleImport::query()->whereKey($importId)->where('attempt_id', $attemptId)->lockForUpdate()->first();

            if ($import === null || ! $import->status->isInProgress()) {
                return null;
            }

            StudioSample::query()->where('studio_sample_import_id', $import->id)->delete();

            $path = $import->file_path;

            $import->forceFill([
                'status' => StudioSampleImportStatus::Failed,
                'error_code' => $error,
                'finished_at' => CarbonImmutable::now(),
                'file_path' => null,
                'current_part' => null,
                'found_count' => 0,
                ...($call !== null ? self::withCall([
                    'input_tokens' => $import->input_tokens,
                    'output_tokens' => $import->output_tokens,
                    'total_tokens' => $import->total_tokens,
                    'latency_ms' => $import->latency_ms,
                ], $call) : []),
            ])->save();

            return [$import, $path];
        });

        if ($outcome === null) {
            return false;
        }

        [$import, $path] = $outcome;

        $this->files->delete($path);

        $this->logger->warning('studio.sample_import.failed', [
            'import_id' => $import->id,
            'attempt_id' => $attemptId,
            'status' => StudioSampleImportStatus::Failed->value,
            'error_code' => $error->value,
            'pieces_done' => $import->pieces_done,
            'pieces_total' => $import->pieces_total,
            ...($call?->logContext() ?? []),
        ]);

        return true;
    }
}
