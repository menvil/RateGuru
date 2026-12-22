<?php

namespace App\Queries\Media;

use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;

/**
 * A file withdrawn from the public disk, by the path a media row names it
 * by — the picture of a post a moderator took out of view, or one of its
 * variants (MediaLifecycleService::withdraw()). Only a path under the
 * withdrawn directory of the private disk that a row names is found, so the
 * moderation address serving these files serves nothing else.
 */
final readonly class WithdrawnMediaFileQuery
{
    public function __construct(private MediaDisks $disks) {}

    /** @return array{location: MediaLocation, mime: string}|null */
    public function find(string $path): ?array
    {
        if (! str_starts_with($path, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/') || str_contains($path, '..')) {
            return null;
        }

        $row = MediaAsset::withTrashed()->whereIn('disk', $this->disks->privateNames())->where('path', $path)->first(['disk', 'mime_type'])
            ?? MediaVariant::query()->whereIn('disk', $this->disks->privateNames())->where('path', $path)->first(['disk', 'mime_type']);

        return $row === null ? null : ['location' => new MediaLocation($row->disk, $path), 'mime' => (string) $row->mime_type];
    }
}
