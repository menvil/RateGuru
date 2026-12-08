<?php

namespace App\Models;

use App\Enums\StudioSampleKind;
use App\Enums\StudioSampleStatus;
use Carbon\CarbonImmutable;
use Database\Factories\StudioSampleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One writing sample in Content Studio's sample library
 * (docs/architecture/studio-sample-library.md): a real title, description,
 * comment or reply, exactly as written, with what the model read in it — its
 * language and every label that fits (StudioSampleLabels) — and what the
 * library works out itself: the hash that tells the same text kept twice,
 * its words and whether it has an emoji.
 *
 * Pending while its import waits for review, Kept once saved; only a kept
 * sample not removed (`excluded_at`) is in the library. The generation reads
 * the library through StudioSamplesQuery, never this model directly.
 *
 * Written only by the sample library's actions (app/Actions/Studio); nothing
 * is fillable, and nothing of it reaches any public page or API.
 *
 * @property int $id
 * @property int $studio_sample_import_id
 * @property StudioSampleKind $kind
 * @property string $text
 * @property string $text_hash
 * @property string $language
 * @property list<string> $intents
 * @property list<string> $abouts
 * @property list<string> $forms
 * @property list<string> $tones
 * @property int $word_count
 * @property bool $has_emoji
 * @property int|null $reply_to_sample_id
 * @property StudioSampleStatus $status
 * @property CarbonImmutable|null $excluded_at
 * @property float $random_key
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StudioSample extends Model
{
    /** @use HasFactory<StudioSampleFactory> */
    use HasFactory;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'studio_sample_import_id' => 'integer',
            'kind' => StudioSampleKind::class,
            'intents' => 'array',
            'abouts' => 'array',
            'forms' => 'array',
            'tones' => 'array',
            'word_count' => 'integer',
            'has_emoji' => 'boolean',
            'reply_to_sample_id' => 'integer',
            'status' => StudioSampleStatus::class,
            'excluded_at' => 'immutable_datetime',
            'random_key' => 'float',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<StudioSampleImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(StudioSampleImport::class, 'studio_sample_import_id');
    }

    /** @return BelongsTo<StudioSample, $this> */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_sample_id');
    }

    /** Whether it is in the library: kept, and not removed. */
    public function isInLibrary(): bool
    {
        return $this->status === StudioSampleStatus::Kept && $this->excluded_at === null;
    }

    /** A random key for a sample written now: a number in [0, 1). */
    public static function newRandomKey(): float
    {
        // 53 bits: every value a double holds exactly, so none rounds up to 1.
        return random_int(0, (1 << 53) - 1) / (1 << 53);
    }
}
