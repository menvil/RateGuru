<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;
use Throwable;

/**
 * Copies to a store every file the site's rows name that it does not have,
 * from the store the site keeps them at now. Nothing is deleted or written
 * over at either: a file already there with its row's length is passed by, so
 * a run cut short is simply run again. What is read is held to the row's
 * fingerprint before it is stored, so a damaged file is told of, never copied.
 */
final readonly class MediaStoreCopier
{
    /** This many in a row that would not go is a store that does not answer, not that many bad files. */
    private const int FAILURES_IN_A_ROW = 10;

    public function __construct(
        private MediaDisks $disks,
        private MediaStorage $storage,
        private MediaStoreContents $contents,
    ) {}

    /**
     * @param  float  $until  no file is begun after it (microtime)
     * @param  (Closure(MediaLocation, ?Throwable): void)|null  $told  after each file: what became of it
     */
    public function copyTo(MediaStoreProvider $provider, float $until, ?Closure $told = null): MediaCopyOutcome
    {
        $there = $this->contents->of($provider);
        $places = ['public' => $this->disks->at($provider, MediaVisibility::Public), 'private' => $this->disks->at($provider, MediaVisibility::Private)];
        [$copied, $failed, $inARow] = [0, 0, 0];

        foreach (MediaFiles::all() as $file) {
            $place = $this->disks->isPublic($file->location->disk) ? 'public' : 'private';
            $bytes = $there[$place][$file->location->path] ?? null;

            if ($bytes !== null && ($file->bytes === null || $bytes === $file->bytes)) {
                continue;
            }

            if (microtime(true) >= $until) {
                return new MediaCopyOutcome($copied, $failed, finished: false);
            }

            try {
                if ($bytes !== null) {
                    throw new RuntimeException("There is another file at the store under this name, {$bytes} bytes long where {$file->bytes} are expected.");
                }

                $this->copy($file, $places[$place], $place === 'public');
                [$copied, $inARow] = [$copied + 1, 0];
                $told !== null && $told($file->location, null);
            } catch (Throwable $exception) {
                $failed++;
                $told !== null && $told($file->location, $exception);

                if (++$inARow >= self::FAILURES_IN_A_ROW) {
                    return new MediaCopyOutcome($copied, $failed, finished: false);
                }
            }
        }

        return new MediaCopyOutcome($copied, $failed, finished: true);
    }

    private function copy(MediaFile $file, Filesystem $to, bool $isPublic): void
    {
        $local = tempnam(sys_get_temp_dir(), 'rg-media-copy-');

        if ($local === false) {
            throw new RuntimeException('Could not make a temporary file to copy a media file through.');
        }

        try {
            $this->storage->copyToFile($file->location, $local);

            if ($file->sha256 !== null && hash_file('sha256', $local) !== $file->sha256) {
                throw new RuntimeException('The file is not the one its row knows: its fingerprint is another.');
            }

            $stream = fopen($local, 'rb');

            if ($stream === false || ! $to->writeStream($file->location->path, $stream, ['visibility' => $isPublic ? 'public' : 'private'])) {
                throw new RuntimeException('The store did not take the file.');
            }

            if ($to->size($file->location->path) !== filesize($local)) {
                throw new RuntimeException('The store has a file of another length than the one it was given.');
            }
        } finally {
            if (isset($stream) && is_resource($stream)) {
                fclose($stream);
            }

            @unlink($local);
        }
    }
}
