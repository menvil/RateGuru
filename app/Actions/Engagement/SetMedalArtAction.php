<?php

namespace App\Actions\Engagement;

use App\Enums\ImageInputSource;
use App\Enums\MediaKind;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Jobs\GenerateMediaVariantsJob;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalTier;
use App\Models\User;
use App\Services\Media\Exceptions\ImageIngestException;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaStoreRequest;
use App\Services\Media\StoredMediaCleaner;
use App\Support\Media\ImageUploadStorer;
use App\Support\Media\MediaAssetCreator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * An administrator gives a medal its picture — or a tier of one in tiers its
 * own — or takes it away (docs/admin/engagement.md, "Medals"), through the
 * media path a game's cover takes (SetGameCoverAction): checked and stored
 * before the transaction, the asset made and the medal or tier pointed at it
 * with the administrator and the medal locked, the previous picture released
 * only afterwards, its sizes made after the commit. Without one, members see
 * the placeholder.
 */
final class SetMedalArtAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly ImageUploadStorer $imageUploadStorer,
        private readonly MediaAssetCreator $mediaAssetCreator,
        private readonly StoredMediaCleaner $storedMediaCleaner,
        private readonly MediaLifecycleService $lifecycleService,
    ) {}

    /**
     * @param  int  $tier  the tier's position, or 0 for the medal's own picture
     *
     * @throws CannotManageEngagementException
     * @throws ImageIngestException when the file is not an image the site takes
     */
    public function handle(User $admin, EngagementMedal $medal, int $tier, UploadedFile $file): void
    {
        if (! Gate::forUser($admin)->allows('manage-engagement')) {
            throw CannotManageEngagementException::becauseUserIsNotAllowed();
        }

        $stored = $this->imageUploadStorer->store($file, MediaStoreRequest::forMedal((int) $admin->id), ImageInputSource::Upload);

        try {
            $assetId = DB::transaction(function () use ($admin, $medal, $tier, $stored): int {
                $locked = $this->allowed($admin);
                $holder = $this->holder($medal, $tier);
                $previous = $holder->art_asset_id;
                $asset = $this->mediaAssetCreator->create($stored, MediaKind::Medal, $locked);
                $holder->forceFill(['art_asset_id' => $asset->id])->save();

                if ($previous !== null) {
                    $this->lifecycleService->releaseUnreferenced(collect([$previous]));
                }

                return $asset->id;
            });
        } catch (Throwable $exception) {
            $this->storedMediaCleaner->deleteIfUnclaimed($stored);

            throw $exception;
        }

        try {
            GenerateMediaVariantsJob::dispatch($assetId)->afterCommit();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @throws CannotManageEngagementException */
    public function remove(User $admin, EngagementMedal $medal, int $tier): void
    {
        DB::transaction(function () use ($admin, $medal, $tier): void {
            $this->allowed($admin);
            $holder = $this->holder($medal, $tier);
            $previous = $holder->art_asset_id;
            $holder->forceFill(['art_asset_id' => null])->save();

            if ($previous !== null) {
                $this->lifecycleService->releaseUnreferenced(collect([$previous]));
            }
        });
    }

    private function allowed(User $admin): User
    {
        $locked = $this->lockActor($admin);

        if ($locked === null || ! Gate::forUser($locked)->allows('manage-engagement')) {
            throw CannotManageEngagementException::becauseUserIsNotAllowed();
        }

        return $locked;
    }

    /** The medal, or its tier, locked: what the picture belongs to. */
    private function holder(EngagementMedal $medal, int $tier): EngagementMedal|EngagementMedalTier
    {
        $current = EngagementMedal::query()->whereKey($medal->id)->lockForUpdate()->first() ?? throw CannotManageEngagementException::because('This medal was deleted meanwhile.');

        if ($tier === 0) {
            return $current;
        }

        return EngagementMedalTier::query()->where('medal_id', $current->id)->where('position', $tier)->lockForUpdate()->first()
            ?? throw CannotManageEngagementException::because('That tier is not the medal’s any more.');
    }
}
