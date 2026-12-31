<?php

namespace App\Models;

use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\ImageOrientation;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\MediaAssetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Master identity for an uploaded media file (a post image or a user
 * avatar). Canonical identity is disk + path; no absolute/canonical URL is
 * stored here — see docs/architecture/media.md.
 *
 * @property MediaKind $kind
 * @property MediaType $media_type
 * @property int|null $duration_ms
 * @property bool $has_audio
 * @property array<string, mixed>|null $metadata
 * @property ContentRating $content_rating
 * @property array<string, float>|null $content_scores
 * @property ContentRatingSource|null $content_rating_source
 * @property Carbon|null $content_rated_at
 * @property MediaStatus $status
 * @property MediaVisibility $visibility
 * @property string $disk
 * @property string $path
 */
class MediaAsset extends Model
{
    /** @use HasFactory<MediaAssetFactory> */
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    /** Unrated until a classifier or a moderator says — as the column's default, before the row is read back. */
    protected $attributes = [
        'content_rating' => 'unknown',
    ];

    protected function casts(): array
    {
        return [
            'kind' => MediaKind::class,
            'media_type' => MediaType::class,
            'content_rating' => ContentRating::class,
            'content_rating_source' => ContentRatingSource::class,
            'content_scores' => 'array',
            'content_rated_at' => 'datetime',
            'duration_ms' => 'integer',
            'has_audio' => 'boolean',
            'status' => MediaStatus::class,
            'visibility' => MediaVisibility::class,
            'orientation' => ImageOrientation::class,
            'byte_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'aspect_ratio' => 'float',
            'metadata' => 'array',
        ];
    }

    /**
     * Videos and GIFs still Processing that arrived at $cutoff or before:
     * past every retry a job that started at once could make — delayed, or
     * lost. Media Diagnostics counts them; media:sweep-videos fails the
     * ones a day old.
     *
     * @param  Builder<MediaAsset>  $query
     * @return Builder<MediaAsset>
     */
    public function scopeVideosProcessingSince(Builder $query, CarbonInterface $cutoff): Builder
    {
        return $query
            ->whereIn('media_type', [MediaType::Video, MediaType::Animation])
            ->where('status', MediaStatus::Processing)
            ->where('created_at', '<=', $cutoff)
            // As waitingSince(). An ISO-8601 UTC string compares as its time does.
            ->where(fn (Builder $retried) => $retried
                ->whereNull('metadata->retried_at')
                ->orWhere('metadata->retried_at', '<=', CarbonImmutable::instance($cutoff)->toIso8601ZuluString()));
    }

    /** Since when an upload waits, or waited, to be made ready: since it arrived, or since an administrator had it tried again. */
    public function waitingSince(): CarbonImmutable
    {
        $retried = $this->metadata['retried_at'] ?? null;

        return is_string($retried)
            ? CarbonImmutable::parse($retried)->setTimezone((string) config('app.timezone'))
            : CarbonImmutable::instance($this->created_at ?? now());
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return HasMany<MediaVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(MediaVariant::class);
    }

    /** @return HasMany<MediaClassification, $this> every classifier's answer about this asset */
    public function classifications(): HasMany
    {
        return $this->hasMany(MediaClassification::class);
    }

    /**
     * The published game versions that show the asset as an upload and so
     * keep it (MediaReferenceChecker).
     *
     * @return BelongsToMany<GameVersion, $this>
     */
    public function gameVersions(): BelongsToMany
    {
        return $this->belongsToMany(GameVersion::class, 'game_version_assets', 'media_asset_id', 'version_id');
    }

    /**
     * The link this file was taken from — the page or file an author or an
     * administrator pasted — for moderators to open the original; null for a
     * file uploaded as it is. A video downloaded before this was recorded
     * still says the address it was downloaded from.
     */
    public function takenFrom(): ?string
    {
        $link = $this->metadata['origin']['link'] ?? $this->metadata['import']['url'] ?? null;

        return is_string($link) && $link !== '' ? $link : null;
    }

    /**
     * What a new asset's metadata says of where it came from.
     *
     * @return array{origin: array{link: string}}|array{}
     */
    public static function originMetadata(?string $takenFrom): array
    {
        return $takenFrom !== null && $takenFrom !== '' ? ['origin' => ['link' => mb_substr($takenFrom, 0, 2048)]] : [];
    }
}
