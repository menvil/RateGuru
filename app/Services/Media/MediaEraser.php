<?php

namespace App\Services\Media;

use App\Enums\MediaStatus;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaVariant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Erases a picture's or video's files for good, whatever still names it
 * (docs/architecture/media.md, "Erasing everywhere"). In two steps: record()
 * inside the caller's transaction writes down which files go and leaves the
 * asset with none, and finish() deletes them once that is committed. A file
 * that would not go stays written down, and media:finish-erasures tries it
 * again until it does.
 *
 * The asset's row stays, deleted: a game or a plan may still name it, and
 * shows it as missing. media:purge takes it once nothing does.
 */
final readonly class MediaEraser
{
    public function __construct(
        private MediaStorage $storage,
    ) {}

    /** Whether its files are still being made: erased now, they would be written again. */
    public static function isBusy(MediaAsset $asset): bool
    {
        return $asset->status === MediaStatus::Processing || VideoAssetProcessor::isRunningFor((int) $asset->id);
    }

    public function record(MediaAsset $asset, ?int $moderationLogId): MediaErasure
    {
        $erasure = MediaErasure::query()->firstOrCreate(
            ['media_asset_id' => $asset->id],
            [
                'checksum_sha256' => $asset->checksum_sha256,
                'source_sha256' => $asset->source_sha256,
                'files' => array_map(fn (MediaLocation $file): array => ['disk' => $file->disk, 'path' => $file->path], $this->filesOf($asset)),
                'moderation_log_id' => $moderationLogId,
                'requested_at' => now(),
            ],
        );

        $asset->variants()->delete();
        $asset->forceFill([
            'visibility' => MediaVisibility::Private,
            // Said by nothing any more: not whose, not what it was called or where it was taken from.
            'original_filename' => null,
            'metadata' => ['files_removed_at' => now()->toIso8601ZuluString()],
            'deleted_at' => $asset->deleted_at ?? now(),
        ])->save();

        return $erasure;
    }

    /** @return bool whether every file is gone */
    public function finish(MediaErasure $erasure): bool
    {
        if ($erasure->finished_at !== null) {
            return true;
        }

        // Under the lock a variant is written and a picture moved under, so neither puts a file back while these go.
        $lock = MediaLifecycleService::assetFilesLock($erasure->media_asset_id);

        if (! $lock->get()) {
            return false;
        }

        try {
            foreach ($erasure->locations() as $location) {
                $this->storage->deleteIfExists($location);
            }

            $erasure->forceFill(['finished_at' => now()])->save();

            return true;
        } catch (Throwable $exception) {
            Log::error('MediaEraser: a file could not be deleted; media:finish-erasures tries it again.', [
                'media_erasure_id' => $erasure->id,
                'exception_class' => $exception::class,
            ]);
            report($exception);

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * Every file of the asset: its own, its variants' and a video's
     * original — and, for a picture a moderator took off the public disk, the
     * public copies a failed move may have left behind.
     *
     * @return list<MediaLocation>
     */
    private function filesOf(MediaAsset $asset): array
    {
        $files = [new MediaLocation($asset->disk, $asset->path), ...$asset->variants()->get()->map(fn (MediaVariant $variant): MediaLocation => new MediaLocation($variant->disk, $variant->path))->all()];
        $prefix = MediaLifecycleService::WITHDRAWN_DIRECTORY.'/';

        foreach ($files as $file) {
            if (str_starts_with($file->path, $prefix)) {
                $files[] = new MediaLocation((string) config('media.disks.public'), substr($file->path, strlen($prefix)));
            }
        }

        $original = VideoOriginal::of($asset);

        return $original === null ? $files : [...$files, $original];
    }
}
