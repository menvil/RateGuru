<?php

namespace App\Queries\Media;

use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;

/**
 * A file withdrawn from the public disk, by the path a media row names it
 * by — the picture of a post a moderator took out of view, or one of its
 * variants (MediaLifecycleService::withdraw()). Only a path under the
 * withdrawn directory of the private disk that a row names is found, so the
 * moderation address serving these files serves nothing else.
 */
final class WithdrawnMediaFileQuery
{
    /** @return array{location: MediaLocation, mime: string}|null */
    public function find(string $path): ?array
    {
        $disk = (string) config('media.disks.private');

        if (! str_starts_with($path, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/') || str_contains($path, '..')) {
            return null;
        }

        $row = MediaAsset::withTrashed()->where('disk', $disk)->where('path', $path)->first(['mime_type'])
            ?? MediaVariant::query()->where('disk', $disk)->where('path', $path)->first(['mime_type']);

        return $row === null ? null : ['location' => new MediaLocation($disk, $path), 'mime' => (string) $row->mime_type];
    }
}
