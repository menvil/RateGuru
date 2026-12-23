<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Services\Media\Exceptions\MediaStorageException;
use Illuminate\Filesystem\FilesystemAdapter;
use Throwable;

final class FilesystemMediaStorage implements MediaStorage
{
    /**
     * Matches media_assets.original_filename's column length, so an unusually
     * long client-supplied filename can't fail the asset insert after the
     * physical upload has already succeeded.
     */
    private const MAX_ORIGINAL_FILENAME_LENGTH = 255;

    public function __construct(
        private readonly MediaDisks $disks,
        private readonly MediaPathGenerator $pathGenerator,
    ) {}

    public function storeNormalized(NormalizedImage $image, MediaStoreRequest $request, ?string $originalFilename): StoredMedia
    {
        $path = $this->pathGenerator->generate($request, $image->extension);

        try {
            $written = $this->disks->filesystem($request->disk)->put(
                $path,
                $image->bytes,
                $request->visibility === MediaVisibility::Public ? 'public' : 'private',
            );
        } catch (Throwable $exception) {
            throw MediaStorageException::couldNotStore($request->disk, $path, $exception);
        }

        if (! $written) {
            throw MediaStorageException::couldNotStore($request->disk, $path);
        }

        return new StoredMedia(
            disk: $request->disk,
            path: $path,
            originalFilename: $originalFilename !== null && mb_strlen($originalFilename) > self::MAX_ORIGINAL_FILENAME_LENGTH
                ? mb_substr($originalFilename, 0, self::MAX_ORIGINAL_FILENAME_LENGTH)
                : $originalFilename,
            mimeType: $image->mimeType,
            extension: $image->extension,
            // Derived from the bytes just written, not trusted from the
            // caller's NormalizedImage::$byteSize, so the persisted metadata
            // can never disagree with what's actually on disk.
            byteSize: strlen($image->bytes),
            width: $image->width,
            height: $image->height,
            checksumSha256: hash('sha256', $image->bytes),
            sourceSha256: $image->sourceSha256,
        );
    }

    public function putContents(MediaLocation $location, string $contents, MediaVisibility $visibility): void
    {
        try {
            $written = $this->disks->filesystem($location->disk)->put(
                $location->path,
                $contents,
                $visibility === MediaVisibility::Public ? 'public' : 'private',
            );
        } catch (Throwable $exception) {
            throw MediaStorageException::couldNotStore($location->disk, $location->path, $exception);
        }

        if (! $written) {
            throw MediaStorageException::couldNotStore($location->disk, $location->path);
        }
    }

    public function putFile(MediaLocation $location, string $localPath, MediaVisibility $visibility): void
    {
        $stream = @fopen($localPath, 'rb');

        if ($stream === false) {
            throw MediaStorageException::couldNotStore($location->disk, $location->path);
        }

        try {
            $written = $this->disks->filesystem($location->disk)->writeStream(
                $location->path,
                $stream,
                ['visibility' => $visibility === MediaVisibility::Public ? 'public' : 'private'],
            );
        } catch (Throwable $exception) {
            throw MediaStorageException::couldNotStore($location->disk, $location->path, $exception);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $written) {
            throw MediaStorageException::couldNotStore($location->disk, $location->path);
        }
    }

    public function copyToFile(MediaLocation $location, string $localPath): void
    {
        $source = $this->readStream($location);
        $target = @fopen($localPath, 'wb');

        try {
            // A download that breaks off ends the stream like its end does: a part of the file would pass for all of it.
            if ($target === false || stream_copy_to_stream($source, $target) !== $this->size($location)) {
                throw MediaStorageException::couldNotReadStream($location->disk, $location->path);
            }
        } finally {
            fclose($source);

            if (is_resource($target)) {
                fclose($target);
            }
        }
    }

    /** @phpstan-impure see MediaStorage::exists() */
    public function exists(MediaLocation $location): bool
    {
        $disk = $this->disks->filesystem($location->disk);

        // The file alone: exists() asks for a directory of the name too, which at a cloud store is another request.
        return $disk instanceof FilesystemAdapter ? $disk->fileExists($location->path) : $disk->exists($location->path);
    }

    public function size(MediaLocation $location): int
    {
        if (! $this->exists($location)) {
            throw MediaStorageException::notFound($location->disk, $location->path);
        }

        return $this->disks->filesystem($location->disk)->size($location->path);
    }

    public function readStream(MediaLocation $location)
    {
        $stream = $this->disks->filesystem($location->disk)->readStream($location->path);

        if ($stream === null) {
            throw MediaStorageException::notFound($location->disk, $location->path);
        }

        return $stream;
    }

    public function delete(MediaLocation $location): void
    {
        if (! $this->disks->filesystem($location->disk)->delete($location->path)) {
            throw MediaStorageException::couldNotDelete($location->disk, $location->path);
        }
    }

    public function deleteIfExists(MediaLocation $location): void
    {
        if (! $this->exists($location)) {
            return;
        }

        $this->delete($location);
    }

    public function allFiles(string $disk, string $directory): array
    {
        return $this->disks->filesystem($disk)->allFiles($directory);
    }

    public function lastModified(MediaLocation $location): int
    {
        if (! $this->exists($location)) {
            throw MediaStorageException::notFound($location->disk, $location->path);
        }

        try {
            return $this->disks->filesystem($location->disk)->lastModified($location->path);
        } catch (Throwable $exception) {
            // The file existed a moment ago (checked above) but the actual
            // metadata read just failed — most plausibly a real race (e.g.
            // a concurrent media:purge --orphans --force deleting this
            // exact file between the two calls, since MediaOrphanScanner's
            // candidates are, by definition, files nothing else is
            // supposed to be relying on). Re-check once more: if it's
            // genuinely gone now, that's a clean, expected notFound(), not
            // a surprising failure. If it still exists, this was some
            // other, real storage problem — preserve and rethrow it
            // as-is rather than mislabeling it as "not found".
            if (! $this->exists($location)) {
                throw MediaStorageException::notFound($location->disk, $location->path, $exception);
            }

            throw $exception;
        }
    }
}
