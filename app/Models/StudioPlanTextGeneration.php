<?php

namespace App\Models;

use App\Enums\StudioPostTextGenerationError;
use App\Enums\StudioPostTextGenerationStatus;
use App\Support\StudioAi\StudioLanguage;
use Carbon\CarbonImmutable;
use Database\Factories\StudioPlanTextGenerationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One batch of a plan's title and description options: what it was written
 * with — the photo (`source_image_asset_id`) and the analysis the same
 * request wrote of it (`source_analysis_hash`, StudioImageDescription::hash())
 * — and its titles and descriptions with the call that wrote them. Written
 * completed, with its analysis, by CompleteStudioImageAnalysisAction; a
 * batch of an earlier generation that ended otherwise keeps its status and
 * error code as history.
 *
 * A batch written for a photo or an analysis the plan no longer has is kept,
 * as history, and suggests nothing for the plan as it is now (isFor()).
 * Nothing is fillable.
 *
 * @property int $id
 * @property int $studio_plan_id
 * @property int $source_image_asset_id
 * @property string $source_analysis_hash
 * @property StudioPostTextGenerationStatus $status
 * @property string $attempt_id
 * @property StudioPostTextGenerationError|null $error_code
 * @property list<string>|null $titles
 * @property list<string>|null $descriptions
 * @property string|null $language the plan's language it was written in; none for a batch written before it was kept
 * @property string|null $model
 * @property string|null $request_id
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $total_tokens
 * @property int|null $latency_ms
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 */
class StudioPlanTextGeneration extends Model
{
    /** @use HasFactory<StudioPlanTextGenerationFactory> */
    use HasFactory;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'studio_plan_id' => 'integer',
            'source_image_asset_id' => 'integer',
            'status' => StudioPostTextGenerationStatus::class,
            'error_code' => StudioPostTextGenerationError::class,
            'titles' => 'array',
            'descriptions' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'latency_ms' => 'integer',
            'requested_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<StudioPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(StudioPlan::class, 'studio_plan_id');
    }

    /**
     * The language this batch was written in: the one it kept — or, for one
     * written before batches kept theirs, the project's default, the only
     * language a post had then.
     */
    public function writtenLanguage(): string
    {
        return is_string($this->language) && $this->language !== '' ? $this->language : StudioLanguage::default();
    }

    /**
     * Whether this batch was written in this language (writtenLanguage()):
     * one that kept none is so only for a post still in the project's
     * default, never once it was given another.
     */
    public function writtenIn(string $language): bool
    {
        return $this->writtenLanguage() === $language;
    }

    /** Whether this batch was written in another language than this one — the post's language changed since. */
    public function writtenInOtherLanguage(string $language): bool
    {
        return ! $this->writtenIn($language);
    }

    /** Whether this batch was written for that photo, with the analysis that hash is of (StudioImageDescription::hash()). */
    public function isFor(?int $imageAssetId, ?string $analysisHash): bool
    {
        return $imageAssetId !== null && $analysisHash !== null
            && $this->source_image_asset_id === $imageAssetId
            && hash_equals($this->source_analysis_hash, $analysisHash);
    }
}
