<?php

namespace App\Actions\Studio;

use App\Actions\Studio\Concerns\LocksStudioPlanDraft;
use App\Exceptions\Studio\CannotManageStudioPlanException;
use App\Models\MediaAsset;
use App\Models\StudioPlan;
use App\Models\User;
use App\Services\Media\Exceptions\VideoIngestException;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\StoredMediaCleaner;
use App\Support\Media\MediaAssetCreator;
use App\Support\Media\VideoProcessingQueue;
use App\Support\Media\VideoUploadStorer;
use App\Support\Observability\DomainLogger;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An administrator gives a Draft a video or an animated GIF, uploaded or by
 * link, through the very path a member's video post takes (CreatePostAction)
 * — the same check of the file, the same asset waiting to be processed, the
 * same media queue (VideoProcessingQueue) — and only the plan in place of
 * the post:
 *
 * 1. the plan is asked first, as it is now, so nothing is stored for a plan
 *    that plainly cannot take it;
 * 2. an uploaded file passes ffprobe and the upload policy and is stored as
 *    it arrived on the private disk (VideoUploadStorer) — slow I/O, so
 *    before any transaction; a link is stored nothing yet, and is fetched by
 *    the queue;
 * 3. in the transaction the administrator's row and then the plan are locked
 *    and asked again (LocksStudioPlanDraft), as for a photo;
 * 4. the asset is made waiting to be processed, owned by the administrator,
 *    `studio_plans.image_asset_id` points at it, the version rises, and the
 *    previous photo or video is released through the media lifecycle;
 * 5. after the commit the media queue takes it: processed into its master,
 *    renditions and poster, then rated SFW or NSFW by the classifiers, and —
 *    once Ready — analysed for the draft from its frames, or from its poster
 *    when fewer than two different frames can be taken
 *    (AnalyseReadyStudioMediaAction, from FinalizePostMediaAction). The
 *    draft can be approved only once it is Ready
 *    (StudioPlanApprovalPreflight).
 *
 * A failure or a refusal past the store removes the file it wrote, unless an
 * asset row claims it.
 */
final class SetStudioPlanVideoAction
{
    use LocksStudioPlanDraft;

    public function __construct(
        private readonly VideoUploadStorer $videoUploadStorer,
        private readonly MediaAssetCreator $mediaAssetCreator,
        private readonly StoredMediaCleaner $storedMediaCleaner,
        private readonly MediaLifecycleService $lifecycleService,
        private readonly VideoProcessingQueue $videoQueue,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * @param  int  $expectedLockVersion  the plan's lock_version as the editor was drawn from it
     *
     * @throws CannotManageStudioPlanException when the administrator may not, or the plan is gone, past its Draft or changed meanwhile
     * @throws VideoIngestException when the file is not a video or GIF the site takes
     */
    public function fromFile(User $admin, StudioPlan $plan, UploadedFile $file, int $expectedLockVersion): void
    {
        $this->assertMayManage($admin, $plan, $expectedLockVersion);

        $stored = $this->videoUploadStorer->store($file, (int) $admin->getKey());

        try {
            $assetId = $this->attach($admin, $plan, $expectedLockVersion, fn (User $owner): MediaAsset => $this->mediaAssetCreator->createProcessing($stored, $owner));
        } catch (Throwable $exception) {
            // The file was written before the transaction; whatever went
            // wrong since must not leave it orphaned on disk.
            $this->storedMediaCleaner->deleteIfUnclaimed($stored->media);

            throw $exception;
        }

        $this->queue($plan, $admin, $assetId, fromLink: false);
    }

    /**
     * @param  string  $videoUrl  the video's address as ResolveMediaLinkAction found it: a file's, or a page's on one of yt-dlp's sites
     * @param  string|null  $takenFrom  the link the administrator gave, kept as where the video came from
     * @param  int  $expectedLockVersion  the plan's lock_version as the editor was drawn from it
     *
     * @throws CannotManageStudioPlanException when the administrator may not, or the plan is gone, past its Draft or changed meanwhile
     */
    public function fromLink(User $admin, StudioPlan $plan, string $videoUrl, ?string $takenFrom, int $expectedLockVersion): void
    {
        $this->assertMayManage($admin, $plan, $expectedLockVersion);

        $assetId = $this->attach($admin, $plan, $expectedLockVersion, fn (User $owner): MediaAsset => $this->mediaAssetCreator->createAwaitingDownload($owner, $videoUrl, $takenFrom));

        $this->queue($plan, $admin, $assetId, fromLink: true);
    }

    /**
     * @throws CannotManageStudioPlanException
     */
    private function assertMayManage(User $admin, StudioPlan $plan, int $expectedLockVersion): void
    {
        if (! $admin->can('manage-studio-plans')) {
            throw CannotManageStudioPlanException::becauseUserIsNotAllowed();
        }

        $this->currentPostDraft((int) $plan->getKey(), $expectedLockVersion, lock: false);
    }

    /**
     * @param  Closure(User): MediaAsset  $create  makes the asset, owned by the locked administrator
     * @return int the new asset's id
     *
     * @throws CannotManageStudioPlanException
     */
    private function attach(User $admin, StudioPlan $plan, int $expectedLockVersion, Closure $create): int
    {
        return DB::transaction(function () use ($admin, $plan, $expectedLockVersion, $create): int {
            [$lockedAdmin] = $this->lockAdministratorAndAuthor($admin);
            $locked = $this->currentPostDraft((int) $plan->getKey(), $expectedLockVersion);
            $previousAssetId = $locked->image_asset_id;

            $asset = $create($lockedAdmin);

            $locked->forceFill([
                'image_asset_id' => $asset->id,
                'lock_version' => $locked->lock_version + 1,
            ])->save();

            if ($previousAssetId !== null) {
                $this->lifecycleService->releaseUnreferenced(collect([(int) $previousAssetId]));
            }

            $plan->setRawAttributes($locked->getAttributes(), true);
            $plan->unsetRelation('imageAsset');

            return (int) $asset->id;
        });
    }

    /**
     * Queued after the commit. One that cannot be queued has failed the
     * asset by then (VideoProcessingQueue): the draft shows it failed and
     * offers to replace it, so the error is reported and goes no further.
     */
    private function queue(StudioPlan $plan, User $admin, int $assetId, bool $fromLink): void
    {
        $this->logger->info('studio_plan.video.updated', [
            'studio_plan_id' => $plan->id,
            'admin_id' => $admin->id,
            'media_asset_id' => $assetId,
            'from_link' => $fromLink,
        ]);

        try {
            $this->videoQueue->start($assetId, $fromLink);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
