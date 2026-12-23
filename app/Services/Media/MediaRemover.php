<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Models\MediaAsset;
use Closure;
use Throwable;

/**
 * Deletes media files from every place the site has them
 * (MediaDisks::everyPlace()), and has the CDN forget the ones anybody could
 * open. The place the site serves from comes first, the CDN right after it: a
 * copy that does not answer never keeps a hidden picture open.
 */
final readonly class MediaRemover
{
    public function __construct(
        private MediaDisks $disks,
        private MediaStorage $storage,
        private MediaAssetDirectory $directory,
        private MediaCdn $cdn,
    ) {}

    /**
     * Everything is tried, whatever fails before it, and the first failure is
     * thrown at the end, for the caller to come back to. Only of a cloud store
     * that failed once nothing more is asked: it does not answer, and each
     * further question would wait for it anew. Files already gone are no
     * failure.
     *
     * @param  list<MediaLocation>  $files  where their rows say, or said
     * @param  MediaAsset|null  $asset  whose directory is emptied too, of what no row names any more (MediaAssetDirectory)
     * @param  bool  $isGone  whether nothing of the asset stays: what was hidden of it goes as well
     * @param  bool  $copiesToo  whether from the copies as well, or from the site's own store alone
     */
    public function remove(array $files, ?MediaAsset $asset = null, bool $isGone = true, bool $copiesToo = true): void
    {
        $failure = null;
        $open = [];

        foreach ($copiesToo ? $this->disks->everyPlace() : [$this->disks->everyPlace()[0]] as $number => [$public, $private]) {
            foreach ($this->steps($files, $asset, $isGone, $public, $private, $open) as $step) {
                try {
                    $step();
                } catch (Throwable $exception) {
                    $failure ??= $exception;

                    if ($this->disks->isACloudPlace($public)) {
                        break;
                    }
                }
            }

            if ($number === 0) {
                // Not before the files are gone: it could keep one again. And whatever would not go: the rest has.
                $unforgotten = $this->cdn->forgetOrLater($open);
                $failure ??= $unforgotten;
            }
        }

        if ($copiesToo && in_array(MediaStoreProvider::CloudflareR2, $this->disks->others(), true)) {
            // The media address leads to R2 for a while before the site keeps its media there, and may have given one meanwhile.
            $unforgotten = $this->cdn->forgetOrLater($open);
            $failure ??= $unforgotten;
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param  list<MediaLocation>  $files
     * @param  list<string>  $open  filled with the paths anybody could open
     * @return list<Closure(): void>
     */
    private function steps(array $files, ?MediaAsset $asset, bool $isGone, string $public, string $private, array &$open): array
    {
        $steps = [];

        foreach ($files as $file) {
            $disk = match (true) {
                $this->disks->isPublic($file->disk) => $public,
                $this->disks->isPrivate($file->disk) => $private,
                default => $file->disk,
            };
            $steps[] = fn () => $this->storage->deleteIfExists(new MediaLocation($disk, $file->path));

            if ($disk === $public) {
                $open[] = $file->path;
            }
        }

        if ($asset !== null) {
            $steps[] = function () use ($asset, $public, &$open): void {
                // Known before the first of them goes: once gone they are listed no more.
                $files = $this->directory->publicFiles($asset, $public);
                array_push($open, ...$files);
                $this->deleteAll($public, $files);
            };
        }

        if ($asset !== null && $isGone) {
            $steps[] = fn () => $this->deleteAll($private, $this->directory->hiddenFiles($asset, $private));
        }

        return $steps;
    }

    /** @param  list<string>  $paths */
    private function deleteAll(string $disk, array $paths): void
    {
        $failure = null;

        foreach ($paths as $path) {
            try {
                $this->storage->deleteIfExists(new MediaLocation($disk, $path));
            } catch (Throwable $exception) {
                $failure ??= $exception;

                if ($this->disks->isACloudPlace($disk)) {
                    break;
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
