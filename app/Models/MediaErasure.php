<?php

namespace App\Models;

use App\Services\Media\MediaLocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A picture or video an administrator erased for good: the files to delete,
 * and the fingerprints the same file is refused by afterwards
 * (docs/architecture/media.md, "Erasing everywhere").
 *
 * @property int $id
 * @property int $media_asset_id
 * @property list<array{disk: string, path: string}> $files
 * @property int|null $moderation_log_id
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable|null $finished_at
 */
class MediaErasure extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'media_asset_id' => 'integer',
            'files' => 'array',
            'moderation_log_id' => 'integer',
            'requested_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return list<MediaLocation> */
    public function locations(): array
    {
        return array_map(fn (array $file): MediaLocation => new MediaLocation($file['disk'], $file['path']), $this->files);
    }

    /** @return HasMany<MediaErasureFingerprint, $this> */
    public function fingerprints(): HasMany
    {
        return $this->hasMany(MediaErasureFingerprint::class);
    }
}
