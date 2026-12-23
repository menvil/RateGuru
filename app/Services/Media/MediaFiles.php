<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use Generator;

/**
 * Every file the site's media rows name: each asset's own, a deleted one's
 * still waiting for its purge too, each variant's, and a video's original
 * while it is kept. What a copy of the media has to hold.
 */
final class MediaFiles
{
    /** @return Generator<int, MediaFile> */
    public static function all(): Generator
    {
        foreach (MediaAsset::withTrashed()->select(['id', 'disk', 'path', 'byte_size', 'checksum_sha256', 'media_type', 'metadata'])->lazyById(500) as $asset) {
            if (self::hasFile($asset)) {
                yield new MediaFile(new MediaLocation($asset->disk, $asset->path), $asset->byte_size, $asset->checksum_sha256);
            }

            $original = $asset->media_type === MediaType::Image ? null : VideoOriginal::of($asset);

            if ($original !== null) {
                yield new MediaFile($original, null, null);
            }
        }

        foreach (MediaVariant::query()->select(['id', 'disk', 'path', 'byte_size', 'checksum_sha256'])->lazyById(500) as $variant) {
            yield new MediaFile(new MediaLocation($variant->disk, $variant->path), $variant->byte_size, $variant->checksum_sha256);
        }
    }

    public static function count(): int
    {
        return iterator_count(self::all());
    }

    /** Not a failed upload whose files were removed, nor a video given by a link and not downloaded yet: neither has one. */
    private static function hasFile(MediaAsset $asset): bool
    {
        $metadata = $asset->metadata ?? [];

        return ! isset($metadata['files_removed_at']) && ! (isset($metadata['import']) && ! isset($metadata['import']['downloaded_at']));
    }
}
