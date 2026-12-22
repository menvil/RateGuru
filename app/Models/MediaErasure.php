<?php

namespace App\Models;

use App\Services\Media\MediaLocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A picture or video an administrator erased for good: the files to delete,
 * and the fingerprints the same file is refused by afterwards
 * (docs/architecture/media.md, "Erasing everywhere").
 *
 * @property int $id
 * @property int $media_asset_id
 * @property string|null $checksum_sha256
 * @property string|null $source_sha256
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

    /**
     * The erasures of a file with one of these fingerprints: what it was
     * uploaded as, or what it is stored as. A file saved from the site and
     * uploaded back is known by the latter.
     *
     * @param  Builder<static>  $query
     * @param  list<string|null>  $fingerprints
     */
    public function scopeOfFile(Builder $query, array $fingerprints): void
    {
        $known = array_values(array_unique(array_filter($fingerprints, fn (?string $fingerprint): bool => $fingerprint !== null && $fingerprint !== '')));

        $query->where(fn (Builder $either) => $either->whereIn('checksum_sha256', $known)->orWhereIn('source_sha256', $known));
    }
}
