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
use App\Support\StudioAi\StudioSampleLibraryCache;
use Carbon\CarbonImmutable;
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
 * row — who may still manage Content Studio — then every import Ready to
 * review, one at a time in ascending id order, its own among them, which must
 * still be Ready to review. Saves therefore run one at a time, for as long as
 * their transactions last: two saved together each lock the other's import
 * while it is still waiting for review, so the second waits for the first to
 * commit and reads what it kept — two imports never both keep the same text.
 */
final class SaveStudioSampleImportAction
{
    use ManagesStudioSampleLibrary;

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

        [$import, $counts, $path] = $this->save($admin, $importId, $ticked);

        $this->files->delete($path);
        StudioSampleLibraryCache::forget();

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

    /**
     * @param  array<int, int>  $ticked  the ticked ids, as keys
     * @return array{0: StudioSampleImport, 1: array{kept: int, duplicates: int, unticked: int}, 2: string|null}
     */
    private function save(User $admin, int $importId, array $ticked): array
    {
        return DB::transaction(function () use ($admin, $importId, $ticked): array {
            $this->lockAdministrator($admin);
            $this->lockImportsWaitingForReview($importId);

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
        });
    }

    /**
     * Every import ready to review, and this one, each locked on its own in
     * ascending id order — as users are (LocksUsersInOrder) — so the order is
     * the same for every save.
     */
    private function lockImportsWaitingForReview(int $importId): void
    {
        $ids = StudioSampleImport::query()
            ->where('status', StudioSampleImportStatus::Review)
            ->orderBy('id')
            ->pluck('id')
            ->push($importId)
            ->unique()
            ->sort()
            ->values();

        foreach ($ids as $id) {
            StudioSampleImport::query()->whereKey($id)->lockForUpdate()->first(['id']);
        }
    }
}
