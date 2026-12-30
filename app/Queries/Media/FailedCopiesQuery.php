<?php

namespace App\Queries\Media;

use App\Models\MediaAsset;
use App\Services\Media\FailedMediaJobReader;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The pictures whose copies could not be made and still are not: a failed
 * GenerateMediaVariantsJob, and no copy written since. A failed job stays when
 * the copies are made some other way — by media:backfill-variants, or by
 * Regenerate, which writes over the row a lost file had — so the job alone
 * does not say that a picture has failed.
 */
final readonly class FailedCopiesQuery
{
    public function __construct(private FailedMediaJobReader $failedJobs) {}

    /**
     * @param  ?int  $assetId  only this picture
     * @return array<int, array{uuid: string, at: CarbonImmutable}> each one's last failure, by asset id
     */
    public function since(CarbonInterface $since, ?int $assetId = null): array
    {
        $failures = $this->failedJobs->lastVariantFailuresSince($since, $assetId);

        if ($failures === []) {
            return [];
        }

        // One removed from the site since is nobody's to try again.
        $madeSince = MediaAsset::query()->whereKey(array_keys($failures))->withMax('variants', 'updated_at')->get(['id'])
            ->mapWithKeys(fn (MediaAsset $picture): array => [(int) $picture->id => $picture->getAttribute('variants_max_updated_at')]);

        return array_filter(
            $failures,
            fn (array $failure, int $id): bool => $madeSince->has($id)
                && ($madeSince->get($id) === null || CarbonImmutable::parse((string) $madeSince->get($id))->lessThanOrEqualTo($failure['at'])),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
