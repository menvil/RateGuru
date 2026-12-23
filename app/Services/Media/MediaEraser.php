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
        private MediaAssetDirectory $directory,
        private MediaCdn $cdn,
        private MediaDisks $disks,
    ) {}

    /** Whether its files are still being made: erased now, they would be written again. */
    public static function isBusy(MediaAsset $asset): bool
    {
        return $asset->status === MediaStatus::Processing || VideoAssetProcessor::isRunningFor((int) $asset->id);
    }

    /** Whether it was erased, read from the mark its row was left with. */
    public static function isErased(MediaAsset $asset): bool
    {
        return isset(($asset->metadata ?? [])['erased_at']);
    }

    public function record(MediaAsset $asset, ?int $moderationLogId): MediaErasure
    {
        $erasure = MediaErasure::query()->firstOrCreate(
            ['media_asset_id' => $asset->id],
            ['files' => [], 'requested_at' => now()],
        );

        // Asked for again — a file came back since, or the first time was cut short: done again, all of it.
        $erasure->forceFill([
            'files' => self::written([...$erasure->locations(), ...$this->filesOf($asset)]),
            'moderation_log_id' => $moderationLogId,
            'finished_at' => null,
        ])->save();

        self::remember($erasure);

        $asset->variants()->delete();
        $asset->forceFill([
            'visibility' => MediaVisibility::Private,
            // Said by nothing any more: not whose, not what it was called or where it was taken from.
            'owner_user_id' => null,
            'original_filename' => null,
            'metadata' => ['files_removed_at' => now()->toIso8601ZuluString(), 'erased_at' => now()->toIso8601ZuluString()],
            'deleted_at' => $asset->deleted_at ?? now(),
        ])->save();

        return $erasure;
    }

    /**
     * Deletes the files written down, and any the asset has got since: a
     * variant whose job was under way, or a picture a moderator's hiding was
     * just moving, and those no row names any more. Under the lock both are written under, so once it is held
     * nothing more comes.
     *
     * @return bool whether every file is gone
     */
    public function finish(MediaErasure $erasure): bool
    {
        if ($erasure->finished_at !== null) {
            return true;
        }

        $lock = MediaLifecycleService::assetFilesLock($erasure->media_asset_id);

        if (! $lock->get()) {
            return false;
        }

        try {
            $asset = MediaAsset::withTrashed()->find($erasure->media_asset_id);
            // A size written since brought a fingerprint of its own, which goes with its row below.
            self::remember($erasure);

            $open = [];

            foreach ([...$erasure->locations(), ...($asset === null ? [] : $this->filesOf($asset))] as $location) {
                foreach ($this->disks->everyCopyOf($location) as $copy) {
                    $this->storage->deleteIfExists($copy);
                }

                if ($this->disks->isPublic($location->disk)) {
                    $open[] = $location->path;
                }
            }

            if ($asset !== null) {
                array_push($open, ...$this->directory->clearEverywhere($asset));
            }

            // Not finished until the CDN has forgotten it: whoever has the address could still open it.
            $this->cdn->forget($open);
            // Last: until then they say which files to come back to.
            $asset?->variants()->delete();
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

    /** Writes down every fingerprint the asset is known by now, for the same file to be refused by. */
    private static function remember(MediaErasure $erasure): void
    {
        foreach (MediaFingerprints::of([(int) $erasure->media_asset_id]) as $fingerprint) {
            $erasure->fingerprints()->firstOrCreate(['sha256' => $fingerprint]);
        }
    }

    /**
     * Every file of the asset: its own, its variants' and a video's
     * original, each also where it would be on the other side of a
     * moderator's hiding — withdrawn to the private disk, or a public copy
     * the move left behind.
     *
     * @return list<MediaLocation>
     */
    private function filesOf(MediaAsset $asset): array
    {
        $files = [
            new MediaLocation($asset->disk, $asset->path),
            ...$asset->variants()->get()->map(fn (MediaVariant $variant): MediaLocation => new MediaLocation($variant->disk, $variant->path))->all(),
        ];
        $prefix = MediaLifecycleService::WITHDRAWN_DIRECTORY.'/';

        foreach ($files as $file) {
            $files[] = str_starts_with($file->path, $prefix)
                ? new MediaLocation($this->disks->publicBeside($file->disk), substr($file->path, strlen($prefix)))
                : new MediaLocation($this->disks->privateBeside($file->disk), $prefix.$file->path);
        }

        $original = VideoOriginal::of($asset);

        return $original === null ? $files : [...$files, $original];
    }

    /**
     * @param  list<MediaLocation>  $files
     * @return list<array{disk: string, path: string}> each once
     */
    private static function written(array $files): array
    {
        $written = [];

        foreach ($files as $file) {
            $written["{$file->disk}\0{$file->path}"] = ['disk' => $file->disk, 'path' => $file->path];
        }

        return array_values($written);
    }
}
