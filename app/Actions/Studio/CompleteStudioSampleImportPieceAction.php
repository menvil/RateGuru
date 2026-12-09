<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleStatus;
use App\Jobs\Studio\ReadStudioSampleImportPieceJob;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleFileStore;
use App\Support\StudioAi\StudioSampleFound;
use App\Support\StudioAi\StudioSamplePieces;
use App\Support\StudioAi\StudioSampleReadResult;
use App\Support\StudioAi\StudioSampleText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps what one part gave: its samples, pending, for the administrator to
 * review — each with its hash, its words, whether it has an emoji and a
 * random key, a reply linked to the sample it answers when the model found
 * both in the part — and the call's metadata added to the import's; then
 * queues the next part. A sample answered is written before its replies,
 * whatever order the model listed them in, so every link is written with
 * its reply and nothing is updated afterwards.
 *
 * In one transaction, on the locked import, and only while it is still
 * Reading under that attempt id with this part the one being read: a part
 * of an import that failed or was discarded meanwhile, or one kept already,
 * keeps nothing. The import moves on to the next part in the file's order
 * (StudioSamplePieces::nextPart()), counting the pieces finished; after the
 * last, it turns to Ready to review and the stored file — read whole by then
 * — is deleted after the commit. Otherwise the next part's job is queued
 * after the commit, behind whatever the queue already holds.
 */
final class CompleteStudioSampleImportPieceAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(
        private readonly StudioSampleFileStore $files,
        private readonly FailStudioSampleImportAction $fail,
        private readonly DomainLogger $logger,
    ) {}

    /** @return bool whether the part was kept */
    public function handle(int $importId, string $attemptId, string $part, StudioSampleReadResult $result): bool
    {
        /** @var array{0: StudioSampleImport, 1: int, 2: string|null, 3: string|null}|null $outcome */
        $outcome = DB::transaction(function () use ($importId, $attemptId, $part, $result): ?array {
            $import = StudioSampleImport::query()->whereKey($importId)->where('attempt_id', $attemptId)->lockForUpdate()->first();

            if ($import === null || $import->status !== StudioSampleImportStatus::Reading || $import->current_part !== $part) {
                return null;
            }

            $now = CarbonImmutable::now();
            $ids = [];

            foreach (self::answeredFirst($result->samples) as $found) {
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

            $next = StudioSamplePieces::nextPart($part, $import->pieces_total);
            $path = $next === null ? $import->file_path : null;

            $import->forceFill([
                'current_part' => $next,
                'pieces_done' => $next !== null ? StudioSamplePieces::pieceOf($next) : $import->pieces_total,
                'found_count' => $import->found_count + count($ids),
                ...self::withCall([
                    'input_tokens' => $import->input_tokens,
                    'output_tokens' => $import->output_tokens,
                    'total_tokens' => $import->total_tokens,
                    'latency_ms' => $import->latency_ms,
                ], $result->call),
                ...($next === null ? ['status' => StudioSampleImportStatus::Review, 'finished_at' => $now, 'file_path' => null] : []),
            ])->save();

            return [$import, count($ids), $path, $next];
        });

        if ($outcome === null) {
            $this->logger->info('studio.sample_import.piece_skipped', [
                'import_id' => $importId,
                'attempt_id' => $attemptId,
                'part' => $part,
                'reason' => 'not_reading',
                ...$result->call->logContext(),
            ]);

            return false;
        }

        [$import, $found, $path, $next] = $outcome;

        $this->logger->info('studio.sample_import.piece_read', [
            'import_id' => $import->id,
            'attempt_id' => $attemptId,
            'part' => $part,
            'pieces_done' => $import->pieces_done,
            'pieces_total' => $import->pieces_total,
            'found' => $found,
            ...$result->call->logContext(),
        ]);

        if ($next !== null) {
            $this->queue($import, $next);

            return true;
        }

        $this->files->delete($path);

        $this->logger->info('studio.sample_import.read', [
            'import_id' => $import->id,
            'attempt_id' => $attemptId,
            'status' => $import->status->value,
            'found_count' => $import->found_count,
            'total_tokens' => $import->total_tokens,
        ]);

        return true;
    }

    /** Queues the next part, or ends the import when the queue cannot take it. */
    private function queue(StudioSampleImport $import, string $part): void
    {
        try {
            ReadStudioSampleImportPieceJob::dispatch($import->id, $import->attempt_id, $part)->afterCommit();
        } catch (Throwable $exception) {
            report($exception);

            $this->fail->handle($import->id, $import->attempt_id, StudioSampleImportError::UnexpectedFailure);
        }
    }

    /**
     * The samples in the model's order, but each one a reply answers moved
     * ahead of that reply. Replies that answer each other in a ring — which
     * no thread has — leave the first of them answering nothing.
     *
     * @param  list<StudioSampleFound>  $samples
     * @return list<StudioSampleFound>
     */
    private static function answeredFirst(array $samples): array
    {
        $byIndex = [];

        foreach ($samples as $found) {
            $byIndex[$found->index] = $found;
        }

        $ordered = [];
        $seen = [];
        $place = function (int $index) use (&$place, &$ordered, &$seen, $byIndex): void {
            if (isset($seen[$index]) || ! isset($byIndex[$index])) {
                return;
            }

            $seen[$index] = true;

            if ($byIndex[$index]->replyTo !== null) {
                $place($byIndex[$index]->replyTo);
            }

            $ordered[] = $byIndex[$index];
        };

        foreach (array_keys($byIndex) as $index) {
            $place($index);
        }

        return $ordered;
    }
}
