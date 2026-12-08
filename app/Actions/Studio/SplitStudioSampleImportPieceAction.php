<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Jobs\Studio\ReadStudioSampleImportPieceJob;
use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSamplePiece;
use App\Support\StudioAi\StudioSamplePieces;
use App\Support\StudioAi\StudioSampleReadCall;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A part the model could not read whole — its answer cut short, or too slow
 * to come — is read in halves instead of failing its import: the import's
 * part to read becomes the part's first half (`3` → `3.0`), whose job is
 * queued after the commit; the second half follows it
 * (StudioSamplePieces::nextPart()). The tokens the cut-short call spent are
 * added to the import's.
 *
 * A part halved StudioSamplePieces::MOST_SPLITS times already, or one that
 * cannot be halved — a screenshot, a few bytes — fails its import as too
 * dense (`part_too_dense`): the file is to be split by the administrator.
 *
 * On the locked import, and only while it is Reading under that attempt id
 * with this part the one being read; otherwise it changes nothing.
 */
final class SplitStudioSampleImportPieceAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(
        private readonly FailStudioSampleImportAction $fail,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @param  StudioSampleImportError  $why  what the part's call gave: cut short, or too slow
     * @return bool whether the part is now read in halves
     */
    public function handle(int $importId, string $attemptId, StudioSamplePiece $piece, StudioSampleImportError $why, ?StudioSampleReadCall $call = null): bool
    {
        if (StudioSamplePieces::depth($piece->part) >= StudioSamplePieces::MOST_SPLITS || StudioSamplePieces::halves($piece) === null) {
            $this->fail->handle($importId, $attemptId, StudioSampleImportError::PartTooDense, $call);

            return false;
        }

        $first = $piece->part.'.0';

        $import = DB::transaction(function () use ($importId, $attemptId, $piece, $first, $call): ?StudioSampleImport {
            $import = StudioSampleImport::query()->whereKey($importId)->where('attempt_id', $attemptId)->lockForUpdate()->first();

            if ($import === null || $import->status !== StudioSampleImportStatus::Reading || $import->current_part !== $piece->part) {
                return null;
            }

            $import->forceFill([
                'current_part' => $first,
                ...($call !== null ? self::withCall([
                    'input_tokens' => $import->input_tokens,
                    'output_tokens' => $import->output_tokens,
                    'total_tokens' => $import->total_tokens,
                    'latency_ms' => $import->latency_ms,
                ], $call) : []),
            ])->save();

            return $import;
        });

        if ($import === null) {
            return false;
        }

        $this->logger->info('studio.sample_import.piece_split', [
            'import_id' => $importId,
            'attempt_id' => $attemptId,
            'part' => $piece->part,
            'next_part' => $first,
            'reason' => $why->value,
            ...($call?->logContext() ?? []),
        ]);

        try {
            ReadStudioSampleImportPieceJob::dispatch($importId, $attemptId, $first)->afterCommit();
        } catch (Throwable $exception) {
            report($exception);

            $this->fail->handle($importId, $attemptId, StudioSampleImportError::UnexpectedFailure);
        }

        return true;
    }
}
