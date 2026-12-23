<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use Carbon\CarbonInterface;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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
        return self::of(fn (Builder $rows): Builder => $rows);
    }

    /**
     * The files of the rows written since: stored, hidden, put back or made again.
     *
     * @return Generator<int, MediaFile>
     */
    public static function changedSince(CarbonInterface $moment): Generator
    {
        return self::of(fn (Builder $rows): Builder => $rows->where('updated_at', '>=', $moment));
    }

    /**
     * @param  Closure(Builder<covariant Model>): Builder<covariant Model>  $which
     * @return Generator<int, MediaFile>
     */
    private static function of(Closure $which): Generator
    {
        foreach (MediaAsset::withTrashed()->tap($which)->select(['id', 'disk', 'path', 'byte_size', 'checksum_sha256', 'media_type', 'metadata'])->lazyById(500) as $asset) {
            if (self::hasFile($asset)) {
                yield new MediaFile(new MediaLocation($asset->disk, $asset->path), $asset->byte_size, $asset->checksum_sha256);
            }

            // Of a failed upload its original went with the rest, though the row still says where it was.
            $original = $asset->media_type === MediaType::Image || isset(($asset->metadata ?? [])['files_removed_at']) ? null : VideoOriginal::of($asset);

            if ($original !== null) {
                yield new MediaFile($original, null, null);
            }
        }

        foreach (MediaVariant::query()->tap($which)->select(['id', 'disk', 'path', 'byte_size', 'checksum_sha256'])->lazyById(500) as $variant) {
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
