<?php

namespace App\Models;

use App\Enums\StudioSampleImportError;
use App\Enums\StudioSampleImportStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\StudioSampleImportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One file — or one pasted text — an administrator gave the sample library
 * (docs/architecture/studio-sample-library.md): who gave it, what it was, the
 * pieces it was cut into and how many of them are read, its state, and the
 * calls that read it. Its samples wait, pending, until the administrator
 * saves or discards it.
 *
 * The call metadata is the calls' together: the model and request id of the
 * last piece read, the tokens and the latency of every piece summed.
 *
 * Written only by the sample library's actions (app/Actions/Studio); nothing
 * is fillable, and nothing of it reaches any public page or API.
 *
 * @property int $id
 * @property int $created_by_user_id
 * @property string $source_name
 * @property string $source_mime
 * @property string|null $file_path
 * @property StudioSampleImportStatus $status
 * @property string $attempt_id
 * @property StudioSampleImportError|null $error_code
 * @property int $pieces_total
 * @property int $pieces_done
 * @property int $piece_bytes
 * @property string|null $current_part
 * @property int $found_count
 * @property int $kept_count
 * @property string|null $model
 * @property string|null $request_id
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $total_tokens
 * @property int|null $latency_ms
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StudioSampleImport extends Model
{
    /** @use HasFactory<StudioSampleImportFactory> */
    use HasFactory;

    /** What a pasted text is called among the imports. */
    public const PASTED_TEXT = 'Pasted text';

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_by_user_id' => 'integer',
            'status' => StudioSampleImportStatus::class,
            'error_code' => StudioSampleImportError::class,
            'pieces_total' => 'integer',
            'pieces_done' => 'integer',
            'piece_bytes' => 'integer',
            'found_count' => 'integer',
            'kept_count' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'latency_ms' => 'integer',
            'requested_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return HasMany<StudioSample, $this> */
    public function samples(): HasMany
    {
        return $this->hasMany(StudioSample::class, 'studio_sample_import_id');
    }

    /**
     * Whether the import is still waiting or reading, yet nothing has moved
     * for longer than any live piece could take: since it was asked for, its
     * first piece was claimed, or its last piece was read. Its worker died,
     * or no worker took it; it may be discarded.
     */
    public function isStale(CarbonInterface $now): bool
    {
        if (! $this->status->isInProgress()) {
            return false;
        }

        $since = collect([$this->requested_at, $this->started_at, $this->updated_at])
            ->filter()
            ->max();

        return $since !== null && $since->lte($now->copy()->subSeconds(self::staleAfterSeconds()));
    }

    /** Whether the import is being read: in progress, and not stale. */
    public function isUnderway(CarbonInterface $now): bool
    {
        return $this->status->isInProgress() && ! $this->isStale($now);
    }

    /**
     * Whether the administrator may discard it: anything not decided yet. One
     * still being read stops there — its next part claims nothing, and a part
     * read meanwhile keeps nothing.
     */
    public function isDiscardable(): bool
    {
        return ! $this->status->isDecided();
    }

    private static function staleAfterSeconds(): int
    {
        $seconds = config('content_studio.sample_library.stale_after_seconds');

        return is_int($seconds) && $seconds > 0 ? $seconds : 300;
    }
}
