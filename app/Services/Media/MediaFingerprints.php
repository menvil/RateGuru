<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\MediaVariant;
use RuntimeException;

/**
 * The SHA-256 of stored files (docs/architecture/media.md, "Fingerprints"):
 * read for a file stored before it was recorded as it was, and gathered for
 * everything a picture is known by.
 */
final readonly class MediaFingerprints
{
    public function __construct(
        private MediaStorage $storage,
    ) {}

    /**
     * Reads the file and records its fingerprint, unless it has one.
     *
     * @return bool|null whether it was recorded; null when the file is not there
     */
    public function record(MediaAsset|MediaVariant $file): ?bool
    {
        if ($file->checksum_sha256 !== null) {
            return false;
        }

        $location = new MediaLocation($file->disk, $file->path);

        if (! $this->storage->exists($location)) {
            return null;
        }

        $stream = $this->storage->readStream($location);

        try {
            $hash = hash_init('sha256');
            $read = hash_update_stream($hash, $stream);
            $checksum = hash_final($hash);
        } finally {
            fclose($stream);
        }

        // A read that breaks off ends the stream like its end does: the fingerprint of a part would stand for good.
        if ($read !== ($size = $this->storage->size($location))) {
            throw new RuntimeException("Read {$read} of {$size} bytes of [{$location->disk}:{$location->path}].");
        }

        // Only while the row still names the file that was read and has no fingerprint: one stored over it meanwhile
        // brought its own. Straight to the table, so a fingerprint is no change to the asset itself.
        return $file->newQueryWithoutScopes()->toBase()
            ->where('id', $file->id)
            ->where('path', $file->path)
            ->whereNull('checksum_sha256')
            ->update(['checksum_sha256' => $checksum]) === 1;
    }

    /** Reads what is missing of a picture's own fingerprint and its sizes'. */
    public function recordAllOf(MediaAsset $asset): void
    {
        foreach ([$asset, ...$asset->variants()->get()] as $file) {
            $this->record($file);
        }
    }

    /**
     * Everything these assets are known by: what each was uploaded as, what
     * it is stored as, and each of its sizes — a picture saved from a page is
     * one of those.
     *
     * @param  list<int>  $assetIds
     * @return list<string>
     */
    public static function of(array $assetIds): array
    {
        return MediaAsset::withTrashed()->whereKey($assetIds)->pluck('checksum_sha256')
            ->merge(MediaAsset::withTrashed()->whereKey($assetIds)->pluck('source_sha256'))
            ->merge(MediaVariant::query()->whereIn('media_asset_id', $assetIds)->pluck('checksum_sha256'))
            ->filter(fn (mixed $fingerprint): bool => is_string($fingerprint) && $fingerprint !== '')
            ->unique()
            ->values()
            ->all();
    }
}
