<?php

namespace App\Queries\Media;

use App\Enums\MediaFailureCause;
use App\Enums\MediaKind;
use App\Enums\MediaResizeMode;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\FailedMediaJobReader;
use App\Services\Media\MediaVariantGenerator;
use App\Services\Media\MediaVariantSpecification;
use App\Services\Media\MediaVariantSpecificationRegistry;
use App\Support\Media\MediaProcessingFigures;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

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

    /** How far back a picture still without copies is news; the audit and media:generate-variants look at older ones. */
    private const int PICTURES_WATCHED_DAYS = 7;

    private const array VIDEO_TYPES = [MediaType::Video, MediaType::Animation];

    public function __construct(
        private FailedMediaJobReader $failedJobs,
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

        $causes = MediaAsset::query()
            ->whereIn('media_type', self::VIDEO_TYPES)
            ->where('status', MediaStatus::Failed)
            // When it failed: nothing touches a failed upload's row after (MediaAssetMetadata).
            ->where('updated_at', '>=', $since)
            ->get(['id', 'metadata'])
            ->countBy(fn (MediaAsset $asset): string => self::causeOf($asset)->value);

        $ready = MediaAsset::query()->whereIn('media_type', self::VIDEO_TYPES)->where('status', MediaStatus::Ready)->whereNotNull('metadata->processed_at');

        return new MediaProcessingFigures(
            waiting: $waiting->count(),
            working: $working->count(),
            waitingSince: self::oldest($waiting->map(fn (MediaAsset $asset): CarbonImmutable => $asset->waitingSince())->all()),
            stuck: $stuck->count(),
            stuckSince: self::oldest($stuck->map(fn (MediaAsset $asset): CarbonImmutable => $asset->waitingSince())->all()),
            stuckAfterMinutes: $limit,
            // An ISO-8601 UTC string compares as its time does.
            done: $ready->clone()->where('metadata->processed_at', '>=', CarbonImmutable::instance($since)->toIso8601ZuluString())->count(),
            lastDoneAt: self::processedAt($ready->clone()->orderByDesc('metadata->processed_at')->first(['id', 'metadata'])),
            failedDownloads: $causes->get(MediaFailureCause::Download->value, 0),
            failedProcessing: $causes->get(MediaFailureCause::Processing->value, 0),
            refused: $causes->get(MediaFailureCause::Refused->value, 0),
            usualSeconds: self::median($ready->clone()->orderByDesc('id')->limit(self::TIMED)->get(['id', 'created_at', 'metadata'])
                ->map(fn (MediaAsset $asset): int => (int) $asset->waitingSince()->diffInSeconds(self::processedAt($asset), true))
                ->all()),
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
        $failed = $this->failedJobs->failedVariantAssetsSince($watchedSince);

        $without = MediaAsset::query()
            ->where('created_at', '>=', $watchedSince)
            ->whereNotIn('id', array_keys($failed))
            ->where(fn (Builder $picture) => $this->isGivenCopies($picture))
            ->whereDoesntHave('variants')
            ->pluck('created_at');
        [$stuck, $waiting] = $without->partition(fn (CarbonInterface $at): bool => $at->lessThanOrEqualTo($stuckBefore));

        $made = MediaAsset::query()->where('media_type', MediaType::Image)->whereHas('variants');
        $failedLately = array_keys(array_filter($failed, fn (CarbonImmutable $at): bool => $at->greaterThanOrEqualTo($since)));

        return new MediaProcessingFigures(
            waiting: $waiting->count(),
            working: null,
            waitingSince: self::oldest($waiting->all()),
            stuck: $stuck->count(),
            stuckSince: self::oldest($stuck->all()),
            stuckAfterMinutes: self::PICTURE_STUCK_AFTER_MINUTES,
            done: $made->clone()->where('created_at', '>=', $since)->count(),
            lastDoneAt: self::instant(MediaVariant::query()->whereHas('asset', fn (Builder $asset) => $asset->where('media_type', MediaType::Image))->orderByDesc('id')->first(['id', 'created_at'])?->created_at),
            failedDownloads: 0,
            failedProcessing: MediaAsset::query()->whereKey($failedLately)->count(),
            refused: 0,
            usualSeconds: self::median($made->clone()->withMax('variants', 'created_at')->orderByDesc('id')->limit(self::TIMED)->get(['id', 'created_at'])
                ->map(fn (MediaAsset $asset): int => (int) $asset->created_at?->diffInSeconds(CarbonImmutable::parse((string) $asset->getAttribute('variants_max_created_at')), true))
                ->all()),
        );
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
