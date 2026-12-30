<?php

namespace App\Queries\Media;

use App\Enums\MediaFailureCause;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\PostStatus;
use App\Enums\StudioPlanStatus;
use App\Jobs\GenerateMediaVariantsJob;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Services\Media\FailedMediaJobReader;
use App\Services\Media\FailedMediaJobRecord;
use App\Support\Media\FailedUpload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The uploads that were not made ready: videos and GIFs that failed, and
 * pictures whose copies could not be made — each with why, what waits for it
 * and whether it can be tried again (RetryFailedUploadAction). Says nothing
 * of the files on disk: what it knows of them is what was recorded.
 */
final readonly class FailedUploadsQuery
{
    /** How long a failure is listed: as long as failed jobs are kept (queue:prune-failed). */
    public const int DAYS = 30;

    /** At most this many of either: a list to act on, not a history. */
    public const int LIMIT = 50;

    public function __construct(private FailedMediaJobReader $failedJobs) {}

    /** @return list<FailedUpload> the last to fail first */
    public function recent(): array
    {
        $videos = $this->failedVideos()
            ->where('updated_at', '>=', now()->subDays(self::DAYS))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get()
            ->all();
        $jobs = $this->failedCopies();
        $pictures = MediaAsset::query()->with('owner:id,username')->whereKey(array_keys($jobs))->get()->all();
        $uploads = $this->described([...$videos, ...$pictures], $jobs);

        usort($uploads, fn (FailedUpload $one, FailedUpload $other): int => [$other->failedAt, $other->asset->id] <=> [$one->failedAt, $one->asset->id]);

        return $uploads;
    }

    /** One of them, however long ago it failed; null for an upload that did not. */
    public function find(int $assetId): ?FailedUpload
    {
        $video = $this->failedVideos()->whereKey($assetId)->first();

        if ($video !== null) {
            return $this->described([$video], [])[0];
        }

        $jobs = array_intersect_key($this->failedCopies(), [$assetId => true]);
        $picture = $jobs === [] ? null : MediaAsset::query()->with('owner:id,username')->find($assetId);

        return $picture === null ? null : $this->described([$picture], $jobs)[0];
    }

    /** @return Builder<MediaAsset> */
    private function failedVideos(): Builder
    {
        return MediaAsset::query()
            ->with('owner:id,username')
            ->whereIn('media_type', [MediaType::Video, MediaType::Animation])
            ->where('status', MediaStatus::Failed);
    }

    /** @return array<int, FailedMediaJobRecord> each picture's last failure, by its asset id */
    private function failedCopies(): array
    {
        return collect($this->failedJobs->recentMediaJobFailures())
            ->filter(fn (FailedMediaJobRecord $job): bool => $job->jobClass === GenerateMediaVariantsJob::class && $job->mediaAssetId !== null)
            // Newest first, and a picture may have failed more than once.
            ->unique('mediaAssetId')
            ->keyBy('mediaAssetId')
            ->all();
    }

    /**
     * @param  list<MediaAsset>  $assets
     * @param  array<int, FailedMediaJobRecord>  $jobs
     * @return list<FailedUpload>
     */
    private function described(array $assets, array $jobs): array
    {
        $ids = array_map(fn (MediaAsset $asset): int => (int) $asset->id, $assets);
        $posts = Post::query()->with('user:id,username')->whereIn('image_asset_id', $ids)->orderBy('id')->get(['id', 'user_id', 'title', 'status', 'image_asset_id'])->keyBy('image_asset_id');
        $plans = StudioPlan::query()->whereIn('image_asset_id', $ids)->orderBy('id')->get(['id', 'title', 'status', 'image_asset_id'])->keyBy('image_asset_id');

        return array_map(function (MediaAsset $asset) use ($jobs, $posts, $plans): FailedUpload {
            $job = $jobs[$asset->id] ?? null;
            $post = $posts->get($asset->id);
            $plan = $plans->get($asset->id);

            return new FailedUpload(
                asset: $asset,
                cause: $job !== null ? MediaFailureCause::Processing : MediaProcessingQuery::causeOf($asset),
                reason: $job !== null ? $job->exceptionSummary : ($asset->processing_error ?? 'No reason was recorded.'),
                failedAt: CarbonImmutable::instance($job !== null ? $job->failedAt : ($asset->updated_at ?? now())),
                whyNotRetried: $job !== null ? null : self::whyNotRetried($asset, $post, $plan),
                post: $post,
                plan: $plan,
            );
        }, $assets);
    }

    private static function whyNotRetried(MediaAsset $video, ?Post $post, ?StudioPlan $plan): ?string
    {
        $cause = MediaProcessingQuery::causeOf($video);

        return match (true) {
            $cause === MediaFailureCause::Refused => 'The file breaks the upload rules: it needs another file.',
            // A post that has left its draft, or a plan done with, waits for nothing.
            $post?->status !== PostStatus::Draft && ! in_array($plan?->status, [StudioPlanStatus::Draft, StudioPlanStatus::Approved, StudioPlanStatus::Running], true) => 'Nothing waits for it any more.',
            $cause === MediaFailureCause::Processing && isset($video->metadata['files_removed_at']) => 'Its file is no longer kept: it needs to be uploaded again.',
            default => null,
        };
    }
}
