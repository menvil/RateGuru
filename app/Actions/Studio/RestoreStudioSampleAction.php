<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\ManagesStudioSampleLibrary;
use App\Enums\StudioSampleStatus;
use App\Exceptions\Studio\CannotManageStudioSamplesException;
use App\Models\StudioSample;
use App\Models\User;
use App\Support\Observability\DomainLogger;
use App\Support\StudioAi\StudioSampleLibraryCache;
use Illuminate\Support\Facades\DB;

/**
 * Restore: a sample removed from the library (ExcludeStudioSampleAction) is
 * in it again, picked, counted and shown as before. Restoring one that is in
 * the library changes nothing.
 *
 * In one transaction, in the project's locking order: the administrator's
 * row — who may still manage Content Studio — then the sample, which must be
 * a kept one.
 */
final class RestoreStudioSampleAction
{
    use ManagesStudioSampleLibrary;

    public function __construct(private readonly DomainLogger $logger) {}

    /**
     * @return bool whether it was restored now
     *
     * @throws CannotManageStudioSamplesException when the administrator may not, or the sample is gone or not kept
     */
    public function handle(User $admin, int $sampleId): bool
    {
        $restored = DB::transaction(function () use ($admin, $sampleId): bool {
            $this->lockAdministrator($admin);

            $sample = StudioSample::query()->whereKey($sampleId)->lockForUpdate()->first();

            if ($sample === null || $sample->status !== StudioSampleStatus::Kept) {
                throw CannotManageStudioSamplesException::becauseSampleIsNotInLibrary();
            }

            if ($sample->excluded_at === null) {
                return false;
            }

            $sample->forceFill(['excluded_at' => null])->save();

            return true;
        });

        if ($restored) {
            StudioSampleLibraryCache::forget();
            $this->logger->info('studio.sample.restored', ['sample_id' => $sampleId, 'admin_id' => $admin->getKey()]);
        }

        return $restored;
    }
}
