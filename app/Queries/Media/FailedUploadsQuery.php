<?php

namespace App\Queries\Media;

use App\Enums\MediaFailureCause;
use App\Enums\MediaStatus;
use App\Enums\PostStatus;
use App\Enums\StudioPlanStatus;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\StudioPlan;
use App\Services\Media\FailedMediaJobReader;
use App\Support\Media\FailedUpload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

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

    public function __construct(
        private FailedCopiesQuery $failedCopies,
        private FailedMediaJobReader $failedJobs,
    ) {}

    /** @return list<FailedUpload> the last to fail first */
    public function recent(): array
    {
        $since = now()->subDays(self::DAYS);
        $videos = MediaProcessingQuery::failedVideos()
            ->with('owner:id,username')
            ->where('updated_at', '>=', $since)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        $failures = $this->failedCopies->since($since);
        uasort($failures, fn (array $one, array $other): int => $other['at'] <=> $one['at']);

        $uploads = [...$this->describedVideos($videos), ...$this->describedPictures(array_slice($failures, 0, self::LIMIT, preserve_keys: true))];
        usort($uploads, fn (FailedUpload $one, FailedUpload $other): int => [$other->failedAt, $other->asset->id] <=> [$one->failedAt, $one->asset->id]);

        return $uploads;
    }

    /** One of them, however many failed since; null for an upload that did not fail, or was made ready. */
    public function find(int $assetId): ?FailedUpload
    {
        $videos = MediaProcessingQuery::failedVideos()->with('owner:id,username')->whereKey($assetId)->get();

        return $videos->isNotEmpty()
            ? $this->describedVideos($videos)[0]
            : ($this->describedPictures($this->failedCopies->since(now()->subDays(self::DAYS), $assetId))[0] ?? null);
    }

    /**
     * @param  Collection<int, MediaAsset>  $videos
     * @return list<FailedUpload>
     */
    private function describedVideos(Collection $videos): array
    {
        [$posts, $plans] = $this->shownBy($videos);
        $again = $this->postedAgain($videos);

        return array_values($videos->map(fn (MediaAsset $video): FailedUpload => new FailedUpload(
            asset: $video,
            cause: MediaProcessingQuery::causeOf($video),
            reason: $video->processing_error ?? 'No reason was recorded.',
            failedAt: CarbonImmutable::instance($video->updated_at ?? now()),
            whyNotRetried: self::whyNotRetried($video, $posts->get($video->id), $plans->get($video->id), $again[$video->id] ?? null),
            post: $posts->get($video->id),
            plan: $plans->get($video->id),
        ))->all());
    }

    /**
     * @param  array<int, array{uuid: string, at: CarbonImmutable}>  $failures
     * @return list<FailedUpload>
     */
    private function describedPictures(array $failures): array
    {
        $pictures = MediaAsset::query()->with('owner:id,username')->whereKey(array_keys($failures))->get();
        [$posts, $plans] = $this->shownBy($pictures);
        $reasons = $this->failedJobs->reasons(array_column($failures, 'uuid'));

        return array_values($pictures->map(fn (MediaAsset $picture): FailedUpload => new FailedUpload(
            asset: $picture,
            cause: MediaFailureCause::Processing,
            reason: $reasons[$failures[$picture->id]['uuid']] ?? 'No reason was recorded.',
            failedAt: $failures[$picture->id]['at'],
            whyNotRetried: null,
            post: $posts->get($picture->id),
            plan: $plans->get($picture->id),
        ))->all());
    }

    /**
     * @param  Collection<int, MediaAsset>  $assets
     * @return array{Collection<int, Post>, Collection<int, StudioPlan>} each by the asset it shows
     */
    private function shownBy(Collection $assets): array
    {
        return [
            Post::query()->with('user')->whereIn('image_asset_id', $assets->modelKeys())->orderBy('id')->get(['id', 'user_id', 'title', 'status', 'image_asset_id'])->keyBy('image_asset_id'),
            StudioPlan::query()->whereIn('image_asset_id', $assets->modelKeys())->orderBy('id')->get(['id', 'title', 'status', 'image_asset_id'])->keyBy('image_asset_id'),
        ];
    }

    /**
     * The other post each video's author has it in, by its file or by its
     * link: told that it failed, they were asked to upload it again. One made
     * after it — or before, had it failed too and been tried again since: of
     * two failed drafts of one video only the first tried again comes out.
     *
     * @param  Collection<int, MediaAsset>  $videos
     * @return array<int, int> the other post's id, by the failed video's
     */
    private function postedAgain(Collection $videos): array
    {
        $files = $videos->pluck('source_sha256')->filter()->unique()->values()->all();
        $links = $videos->map(fn (MediaAsset $video): ?string => $video->takenFrom())->filter()->unique()->values()->all();

        if ($files === [] && $links === []) {
            return [];
        }

        $others = MediaAsset::query()
            ->whereIn('owner_user_id', $videos->pluck('owner_user_id')->unique()->all())
            ->whereIn('status', [MediaStatus::Ready, MediaStatus::Processing])
            ->where(fn (Builder $same) => $same->whereIn('source_sha256', $files)->orWhereIn('metadata->origin->link', $links)->orWhereIn('metadata->import->url', $links))
            ->get(['id', 'owner_user_id', 'source_sha256', 'metadata', 'created_at']);
        // Also one a moderator turned down: publishing it from here would undo that.
        $posts = Post::query()->whereIn('image_asset_id', $others->modelKeys())->where('status', '!=', PostStatus::Deleted)->orderBy('id')->pluck('id', 'image_asset_id');
        $again = [];

        foreach ($videos as $video) {
            $other = $others->first(fn (MediaAsset $other): bool => ($other->id > $video->id || $other->waitingSince()->greaterThan($video->created_at))
                && $other->owner_user_id === $video->owner_user_id
                && $posts->has($other->id)
                && (($video->source_sha256 !== null && $other->source_sha256 === $video->source_sha256) || ($video->takenFrom() !== null && $other->takenFrom() === $video->takenFrom())));

            if ($other !== null) {
                $again[(int) $video->id] = (int) $posts->get($other->id);
            }
        }

        return $again;
    }

    private static function whyNotRetried(MediaAsset $video, ?Post $post, ?StudioPlan $plan, ?int $postedAgain): ?string
    {
        $cause = MediaProcessingQuery::causeOf($video);
        $draft = $post?->status === PostStatus::Draft;

        return match (true) {
            $cause === MediaFailureCause::Refused => 'The file breaks the upload rules: it needs another file.',
            // A post that has left its draft, or a plan done with, waits for nothing.
            ! $draft && ! in_array($plan?->status, [StudioPlanStatus::Draft, StudioPlanStatus::Approved, StudioPlanStatus::Running], true) => 'Nothing waits for it any more.',
            $cause === MediaFailureCause::Processing && isset($video->metadata['files_removed_at']) => 'Its file is no longer kept: it needs to be uploaded again.',
            $draft && $postedAgain !== null => "Its author has the same video in another post: #{$postedAgain}.",
            $draft && $post->user?->canCreateContent() !== true => 'Its author may not post now, so it would stay a draft.',
            default => null,
        };
    }
}
