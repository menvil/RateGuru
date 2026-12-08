<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleStatus;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleFileStore;
use App\Support\StudioAi\StudioSampleReadResult;
use App\Support\StudioAi\StudioSampleText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps what one piece gave: its samples, pending, for the administrator to
 * review — each with its hash, its words, whether it has an emoji and a
 * random key, a reply linked to the sample it answers when the model found
 * both in the piece — and the call's metadata added to the import's.
 *
 * In one transaction, on the locked import, and only while it is still
 * Reading under that attempt id: pieces read side by side by several workers
 * are counted one at a time, and one of an import that failed or was
 * discarded meanwhile keeps nothing. The piece that makes `pieces_done` reach
 * `pieces_total` turns the import to Ready to review, and the stored file —
 * read whole by then — is deleted after the commit.
 */
final class CompleteStudioSampleImportPieceAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(
        private readonly StudioSampleFileStore $files,
        private readonly DomainLogger $logger,
    ) {}

    /** @return bool whether the piece was kept */
    public function handle(int $importId, string $attemptId, int $pieceIndex, StudioSampleReadResult $result): bool
    {
        /** @var array{0: StudioSampleImport, 1: int, 2: string|null}|null $outcome */
        $outcome = DB::transaction(function () use ($importId, $attemptId, $result): ?array {
            $import = StudioSampleImport::query()->whereKey($importId)->where('attempt_id', $attemptId)->lockForUpdate()->first();

            if ($import === null || $import->status !== StudioSampleImportStatus::Reading) {
                return null;
            }

            $now = CarbonImmutable::now();
            $ids = [];

            foreach ($result->samples as $found) {
                $sample = new StudioSample;
                $sample->forceFill([
                    'studio_sample_import_id' => $import->id,
                    'kind' => $found->kind,
                    'text' => $found->text,
                    'text_hash' => StudioSampleText::hash($found->text),
                    'language' => $found->language,
                    'intents' => $found->intents,
                    'abouts' => $found->abouts,
                    'forms' => $found->forms,
                    'tones' => $found->tones,
                    'word_count' => StudioSampleText::wordCount($found->text),
                    'has_emoji' => StudioSampleText::hasEmoji($found->text),
                    'reply_to_sample_id' => $found->replyTo !== null ? ($ids[$found->replyTo] ?? null) : null,
                    'status' => StudioSampleStatus::Pending,
                    'random_key' => StudioSample::newRandomKey(),
                ])->save();

                $ids[$found->index] = $sample->id;
            }

            // A reply the model listed before the sample it answers is linked
            // once both are written.
            foreach ($result->samples as $found) {
                if ($found->replyTo !== null && $found->replyTo > $found->index && isset($ids[$found->replyTo])) {
                    StudioSample::query()->whereKey($ids[$found->index])->update(['reply_to_sample_id' => $ids[$found->replyTo]]);
                }
            }

            $piecesDone = min($import->pieces_total, $import->pieces_done + 1);
            $finished = $piecesDone >= $import->pieces_total;
            $path = $finished ? $import->file_path : null;

            $import->forceFill([
                'pieces_done' => $piecesDone,
                'found_count' => $import->found_count + count($ids),
                ...self::withCall([
                    'input_tokens' => $import->input_tokens,
                    'output_tokens' => $import->output_tokens,
                    'total_tokens' => $import->total_tokens,
                    'latency_ms' => $import->latency_ms,
                ], $result->call),
                ...($finished ? ['status' => StudioSampleImportStatus::Review, 'finished_at' => $now, 'file_path' => null] : []),
            ])->save();

            return [$import, count($ids), $path];
        });

        if ($outcome === null) {
            $this->logger->info('studio.sample_import.discarded', [
                'import_id' => $importId,
                'attempt_id' => $attemptId,
                'piece' => $pieceIndex,
                'reason' => 'not_reading',
                ...$result->call->logContext(),
            ]);

            return false;
        }

        [$import, $found, $path] = $outcome;

        $this->logger->info('studio.sample_import.piece_read', [
            'import_id' => $import->id,
            'attempt_id' => $attemptId,
            'piece' => $pieceIndex,
            'pieces_done' => $import->pieces_done,
            'pieces_total' => $import->pieces_total,
            'found' => $found,
            ...$result->call->logContext(),
        ]);

        if ($import->status === StudioSampleImportStatus::Review) {
            $this->files->delete($path);

            $this->logger->info('studio.sample_import.read', [
                'import_id' => $import->id,
                'attempt_id' => $attemptId,
                'status' => $import->status->value,
                'found_count' => $import->found_count,
                'total_tokens' => $import->total_tokens,
            ]);
        }

        return true;
    }
}
