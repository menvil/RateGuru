<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleImportStatus;
use App\Enums\StudioSampleStatus;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Models\StudioSample;
use App\Models\StudioSampleImport;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleFileStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Save on a reviewed import: the samples the administrator ticked join the
 * library, and nothing else of the import is kept.
 *
 * A ticked sample is kept unless the library already keeps the same text —
 * by its hash, a sample removed from the library included, so a removal is
 * never undone by uploading the file again — or the import holds it twice,
 * when the first is kept: either is a duplicate, and deleted. A sample not
 * ticked is deleted. The import becomes Saved, with how many it kept and
 * when it was decided.
 *
 * In one transaction, in the project's locking order: the administrator's
 * row — who may still manage Content Studio — then the import, which must
 * still be Ready to review. Saves run one at a time (a lock of the library's
 * own), so two imports saved at the same moment never both keep the same
 * text.
 */
final class SaveStudioSampleImportAction
{
    use ManagesStudioSampleLibrary;

    /** Seconds one save may hold the library's lock, and wait for it. */
    private const LOCK_SECONDS = 30;

    private const WAIT_SECONDS = 10;

    public function __construct(
        private readonly StudioSampleFileStore $files,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @param  array<mixed>  $tickedSampleIds  the import's samples the administrator ticked; anything else is ignored
     * @return array{kept: int, duplicates: int, unticked: int}
     *
     * @throws CannotManageStudioSamplesException when the administrator may not, or the import is gone or not ready to review
     */
    public function handle(User $admin, int $importId, array $tickedSampleIds): array
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioSamplesException::becauseUserIsNotAllowed();
        }

        $ticked = array_flip(array_map(intval(...), array_filter($tickedSampleIds, is_numeric(...))));

        /** @var array{0: StudioSampleImport, 1: array{kept: int, duplicates: int, unticked: int}, 2: string|null} $outcome */
        $outcome = Cache::lock('studio-sample-library:save', self::LOCK_SECONDS)->block(self::WAIT_SECONDS, fn (): array => DB::transaction(function () use ($admin, $importId, $ticked): array {
            $this->lockAdministrator($admin);

            $import = StudioSampleImport::query()->whereKey($importId)->lockForUpdate()->first();

            if ($import === null) {
                throw CannotManageStudioSamplesException::becauseImportIsGone();
            }

            if ($import->status !== StudioSampleImportStatus::Review) {
                throw CannotManageStudioSamplesException::becauseOfItsStatus($import->status);
            }

            $pending = StudioSample::query()
                ->where('studio_sample_import_id', $import->id)
                ->where('status', StudioSampleStatus::Pending)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'text_hash']);

            $chosen = $pending->filter(fn (StudioSample $sample): bool => isset($ticked[$sample->id]));
            $inLibrary = [];

            foreach ($chosen->pluck('text_hash')->unique()->chunk(500) as $hashes) {
                StudioSample::query()
                    ->where('status', StudioSampleStatus::Kept)
                    ->whereIn('text_hash', $hashes->all())
                    ->pluck('text_hash')
                    ->each(function (string $hash) use (&$inLibrary): void {
                        $inLibrary[$hash] = true;
                    });
            }

            $keep = [];
            $duplicates = 0;

            foreach ($chosen as $sample) {
                if (isset($inLibrary[$sample->text_hash])) {
                    $duplicates++;

                    continue;
                }

                $inLibrary[$sample->text_hash] = true;
                $keep[] = $sample->id;
            }

            $now = CarbonImmutable::now();

            foreach (array_chunk($keep, 500) as $ids) {
                StudioSample::query()->whereKey($ids)->update(['status' => StudioSampleStatus::Kept->value, 'updated_at' => $now]);
            }

            StudioSample::query()
                ->where('studio_sample_import_id', $import->id)
                ->where('status', StudioSampleStatus::Pending)
                ->delete();

            $path = $import->file_path;

            $import->forceFill([
                'status' => StudioSampleImportStatus::Saved,
                'kept_count' => count($keep),
                'decided_at' => $now,
                'file_path' => null,
            ])->save();

            return [$import, ['kept' => count($keep), 'duplicates' => $duplicates, 'unticked' => $pending->count() - $chosen->count()], $path];
        }));

        [$import, $counts, $path] = $outcome;

        $this->files->delete($path);

        $this->logger->info('studio.sample_import.saved', [
            'import_id' => $import->id,
            'admin_id' => $admin->getKey(),
            'status' => $import->status->value,
            'found_count' => $import->found_count,
            'kept_count' => $counts['kept'],
            'duplicate_count' => $counts['duplicates'],
            'unticked_count' => $counts['unticked'],
        ]);

        return $counts;
    }
}
