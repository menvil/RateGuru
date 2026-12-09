<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleStatus;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Models\StudioSample;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleLibraryCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Remove from library: a kept sample is no longer picked, counted or shown in
 * the library, yet it is kept — `excluded_at` says since when — so Restore
 * (RestoreStudioSampleAction) brings it back, and the same text uploaded
 * again is still known as a duplicate. Removing a sample already removed
 * changes nothing.
 *
 * In one transaction, in the project's locking order: the administrator's
 * row — who may still manage Content Studio — then the sample, which must be
 * a kept one.
 */
final class ExcludeStudioSampleAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(private readonly DomainLogger $logger) {}

    /**
     * @return bool whether it was removed now
     *
     * @throws CannotManageStudioSamplesException when the administrator may not, or the sample is gone or not in the library
     */
    public function handle(User $admin, int $sampleId): bool
    {
        $removed = DB::transaction(function () use ($admin, $sampleId): bool {
            $this->lockAdministrator($admin);

            $sample = StudioSample::query()->whereKey($sampleId)->lockForUpdate()->first();

            if ($sample === null || $sample->status !== StudioSampleStatus::Kept) {
                throw CannotManageStudioSamplesException::becauseSampleIsNotInLibrary();
            }

            if ($sample->excluded_at !== null) {
                return false;
            }

            $sample->forceFill(['excluded_at' => CarbonImmutable::now()])->save();

            return true;
        });

        if ($removed) {
            StudioSampleLibraryCache::forget();
            $this->logger->info('studio.sample.excluded', ['sample_id' => $sampleId, 'admin_id' => $admin->getKey()]);
        }

        return $removed;
    }
}
