<?php

namespace App\Queries\Media;

use App\Enums\MediaFailureCause;
use App\Enums\MediaKind;
use App\Enums\MediaResizeMode;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaVariantGenerator;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;
use App\Support\Media\MediaProcessingFigures;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * How making uploads ready goes: what waits, what is being made, what is
 * stuck, what was made ready or failed over the last day, and how long it
 * usually takes. Asked of the uploads themselves, never of the queue, so it
 * says the same whatever carries the jobs.
 *
 * Figures only — FailedUploadsQuery reads the failures themselves — and
 * light enough to be read every minute. Who may see them is for the caller
 * to ask.
 */
final readonly class MediaProcessingQuery
{
    /** What the day's figures cover. */
    public const int WINDOW_HOURS = 24;

    /** How many of the last uploads made ready the usual time is taken from. */
    public const int TIMED = 50;

    /**
     * A picture without a single copy this long after it came has been
     * through every attempt of GenerateMediaVariantsJob, waits included.
     */
    public const int PICTURE_STUCK_AFTER_MINUTES = 15;

    /** How long ago a picture may have come, or been tried again, and still be counted: media:generate-variants looks at older ones. */
    private const int PICTURES_WATCHED_DAYS = 7;

    private const array VIDEO_TYPES = [MediaType::Video, MediaType::Animation];

    public function __construct(
        private FailedCopiesQuery $failedCopies,
        private MediaVariantSpecificationRegistry $variants,
    ) {}

    /** Videos and GIFs: brought here if given by a link, then made into what pages play. */
    public function videos(): MediaProcessingFigures
    {
        $since = now()->subHours(self::WINDOW_HOURS);
        $limit = self::videoStuckAfterMinutes();

        $processing = MediaAsset::query()->whereIn('media_type', self::VIDEO_TYPES)->where('status', MediaStatus::Processing)->get(['id', 'created_at', 'metadata']);
        [$stuck, $going] = $processing->partition(fn (MediaAsset $asset): bool => $asset->waitingSince()->lessThanOrEqualTo(now()->subMinutes($limit)));
        [$working, $waiting] = $going->partition(fn (MediaAsset $asset): bool => isset($asset->metadata['processing_started_at']));

        $failed = self::failedVideos()
            // When it failed: nothing moves it on a failed upload's row after (MediaAssetMetadata).
            ->where('updated_at', '>=', $since)
            ->get(['id', 'metadata', 'updated_at']);
        $causes = $failed->countBy(fn (MediaAsset $asset): string => self::causeOf($asset)->value);

        // An ISO-8601 UTC string compares, and sorts, as its time does.
        $ready = MediaAsset::query()->whereIn('media_type', self::VIDEO_TYPES)->where('status', MediaStatus::Ready)->whereNotNull('metadata->processed_at');
        $timed = $ready->clone()->orderByDesc('metadata->processed_at')->orderByDesc('id')->limit(self::TIMED)->get(['id', 'created_at', 'metadata']);

        return new MediaProcessingFigures(
            waiting: $waiting->count(),
            working: $working->count(),
            waitingSince: self::oldest($waiting->map(fn (MediaAsset $asset): CarbonImmutable => $asset->waitingSince())->all()),
            stuck: $stuck->count(),
            stuckSince: self::oldest($stuck->map(fn (MediaAsset $asset): CarbonImmutable => $asset->waitingSince())->all()),
            stuckAfterMinutes: $limit,
            done: $ready->clone()->where('metadata->processed_at', '>=', CarbonImmutable::instance($since)->toIso8601ZuluString())->count(),
            lastDoneAt: self::processedAt($timed->first()),
            failedDownloads: $causes->get(MediaFailureCause::Download->value, 0),
            failedProcessing: $causes->get(MediaFailureCause::Processing->value, 0),
            refused: $causes->get(MediaFailureCause::Refused->value, 0),
            lastFailedAt: self::instant($failed->max('updated_at')),
            usualSeconds: self::median($timed->map(fn (MediaAsset $asset): int => (int) $asset->waitingSince()->diffInSeconds(self::processedAt($asset), true))->all()),
        );
    }

    /**
     * Pictures — posts', avatars, medals' — whose copies for pages are made
     * after they are stored. Shown meanwhile as they came, so one that waits
     * or failed is heavier to load, not missing.
     */
    public function photos(): MediaProcessingFigures
    {
        $since = now()->subHours(self::WINDOW_HOURS);
        $stuckBefore = now()->subMinutes(self::PICTURE_STUCK_AFTER_MINUTES);
        $watchedSince = now()->subDays(self::PICTURES_WATCHED_DAYS);
        $failed = $this->failedCopies->since($watchedSince);
        $failedLately = array_filter(array_column($failed, 'at'), fn (CarbonImmutable $at): bool => $at->greaterThanOrEqualTo($since));

        $lately = fn (Builder $picture): Builder => $picture
            ->where('created_at', '>=', $watchedSince)
            ->orWhere('metadata->retried_at', '>=', CarbonImmutable::instance($watchedSince)->toIso8601ZuluString());

        $without = MediaAsset::query()
            ->where($lately)
            ->whereNotIn('id', array_keys($failed))
            ->where(fn (Builder $picture) => $this->isGivenCopies($picture))
            ->whereDoesntHave('variants')
            ->get(['id', 'created_at', 'metadata'])
            ->map(fn (MediaAsset $picture): CarbonImmutable => $picture->waitingSince());
        [$stuck, $waiting] = $without->partition(fn (CarbonImmutable $since): bool => $since->lessThanOrEqualTo($stuckBefore));

        // Not one that has some of them and failed at the rest.
        $pictures = MediaAsset::query()->where('media_type', MediaType::Image)->whereNotIn('id', array_keys($failed))->whereHas('variants');
        $made = $pictures->clone()->where($lately);
        $last = self::lastMade($made, self::TIMED);
        // None came for a week: the last one before, whenever it was.
        $lastDone = ($last->first() ?? self::lastMade($pictures, 1)->first())?->getAttribute('variants_min_created_at');

        return new MediaProcessingFigures(
            waiting: $waiting->count(),
            working: null,
            waitingSince: self::oldest($waiting->all()),
            stuck: $stuck->count(),
            stuckSince: self::oldest($stuck->all()),
            stuckAfterMinutes: self::PICTURE_STUCK_AFTER_MINUTES,
            done: $made->clone()
                ->whereHas('variants', fn (Builder $copy) => $copy->where('created_at', '>=', $since))
                ->whereDoesntHave('variants', fn (Builder $copy) => $copy->where('created_at', '<', $since))
                ->count(),
            lastDoneAt: is_string($lastDone) ? CarbonImmutable::parse($lastDone) : null,
            failedDownloads: 0,
            failedProcessing: count($failedLately),
            refused: 0,
            lastFailedAt: $failedLately === [] ? null : max($failedLately),
            usualSeconds: self::median($last->map(fn (MediaAsset $picture): ?int => self::secondsToCopies($picture))->filter(fn (?int $seconds): bool => $seconds !== null)->all()),
        );
    }

    /**
     * Videos and GIFs that failed and whose file is still where it failed:
     * one its author deleted since is withdrawn, which moves its row's time
     * and leaves nothing to do about it.
     *
     * @return Builder<MediaAsset>
     */
    public static function failedVideos(): Builder
    {
        return MediaAsset::query()
            ->whereIn('media_type', self::VIDEO_TYPES)
            ->where('status', MediaStatus::Failed)
            ->where('path', 'not like', MediaLifecycleService::WITHDRAWN_DIRECTORY.'/%');
    }

    /**
     * Past every retry a job that started at once could make: delayed, or
     * lost. The same window after which it stops counting against its
     * author's videos in progress; media:sweep-videos fails it a day on.
     */
    public static function videoStuckAfterMinutes(): int
    {
        return (int) config('uploads.videos.processing_window_minutes');
    }

    /** Why a failed video or GIF did. */
    public static function causeOf(MediaAsset $video): MediaFailureCause
    {
        $metadata = $video->metadata ?? [];

        return match (true) {
            isset($metadata['refused_at']) => MediaFailureCause::Refused,
            is_string($metadata['import']['url'] ?? null) && ! isset($metadata['import']['downloaded_at']) => MediaFailureCause::Download,
            default => MediaFailureCause::Processing,
        };
    }

    /**
     * Pictures some copy is always made of: their format is one copies are
     * made in, and they are not too small for every copy their kind has.
     *
     * @param  Builder<MediaAsset>  $query
     * @return Builder<MediaAsset>
     */
    private function isGivenCopies(Builder $query): Builder
    {
        return $query
            ->where('media_type', MediaType::Image)
            ->where('status', MediaStatus::Ready)
            ->whereIn('mime_type', MediaVariantGenerator::RASTER_MIME_TYPES)
            ->where(function (Builder $kinds): void {
                foreach (MediaKind::cases() as $kind) {
                    $specifications = collect($this->variants->for($kind));
                    $cropped = $specifications->every(fn (MediaVariantSpecification $specification): bool => $specification->mode !== MediaResizeMode::Contain);
                    $kinds->orWhere(fn (Builder $one) => $one
                        ->where('kind', $kind)
                        ->when($cropped, fn (Builder $large) => $large
                            ->where('width', '>=', $specifications->min('maxWidth'))
                            ->where('height', '>=', $specifications->min('maxHeight'))));
                }
            });
    }

    /**
     * The last of the pictures made ready, the last first: by its first copy,
     * so one that waited out a stopped worker counts from the day it was made,
     * and one given another kind of copy later does not count again.
     *
     * @param  Builder<MediaAsset>  $pictures  that have copies
     * @return Collection<int, MediaAsset>
     */
    private static function lastMade(Builder $pictures, int $count): Collection
    {
        return $pictures->clone()
            ->select(['id', 'created_at', 'metadata'])
            ->withMin('variants', 'created_at')
            ->with('variants:id,media_asset_id,created_at')
            ->orderByDesc('variants_min_created_at')
            ->orderByDesc('id')
            ->limit($count)
            ->get();
    }

    /**
     * How long a picture took to have all the copies its upload is given: to
     * the last of those made in one go. Copies of a kind added to the site
     * later are made long after, and say nothing of it.
     */
    private static function secondsToCopies(MediaAsset $picture): ?int
    {
        $since = $picture->waitingSince();
        $made = $picture->variants->map(fn (MediaVariant $copy): ?CarbonImmutable => self::instant($copy->created_at))
            ->filter(fn (?CarbonImmutable $at): bool => $at !== null && $at->greaterThanOrEqualTo($since));
        $first = $made->min();

        return $first === null ? null : (int) $since->diffInSeconds(
            $made->filter(fn (CarbonImmutable $at): bool => $at->lessThanOrEqualTo($first->addMinutes(self::PICTURE_STUCK_AFTER_MINUTES)))->max(),
            true,
        );
    }

    private static function processedAt(?MediaAsset $asset): ?CarbonImmutable
    {
        $at = $asset?->metadata['processed_at'] ?? null;

        return is_string($at) ? CarbonImmutable::parse($at)->setTimezone((string) config('app.timezone')) : null;
    }

    private static function instant(?CarbonInterface $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::instance($at);
    }

    /** @param  array<int, CarbonInterface>  $times */
    private static function oldest(array $times): ?CarbonImmutable
    {
        return $times === [] ? null : self::instant(min($times));
    }

    /** @param  array<int, int>  $seconds */
    private static function median(array $seconds): ?int
    {
        return $seconds === [] ? null : (int) round((float) collect($seconds)->median());
    }
}
