<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\Exceptions\MediaStorageException;

/**
 * Finds physical files with no matching MediaAsset/MediaVariant row at all —
 * distinct from (and scanned separately from) "a row exists but its file is
 * missing", which media:generate-variants --missing-only and
 * MediaLifecycleService::purge() already handle on the DB-driven side.
 * Read-only: this class only ever reports candidates, never deletes
 * anything — deletion is a separate, explicit opt-in the caller performs
 * (MediaLifecycleService::purgeOrphanFile()).
 *
 * Scans every media directory of each public place, and the originals
 * directory of each closed one, where video uploads wait and are kept a while
 * after processing (MediaDisks::places()). A file is known by its path at any
 * place of its kind: one kept at two stores has one row.
 */
final class MediaOrphanScanner
{
    public function __construct(
        private readonly MediaStorage $storage,
        private readonly MediaDisks $disks,
    ) {}

    /**
     * @return list<MediaLocation> physical files with no matching DB row,
     *                             older than config('media.lifecycle.orphan_grace_hours')
     *                             — an in-flight upload from moments ago is
     *                             never flagged.
     */
    public function scan(): array
    {
        $known = $this->knownLocations();
        $cutoff = now()->subHours((int) config('media.lifecycle.orphan_grace_hours'))->getTimestamp();

        // Every media directory on the public disk, the private disk's
        // originals — where a video upload waits, and is kept a while after —
        // and its withdrawn pictures, taken off the public disk once their
        // post's removal was finalised (MediaLifecycleService::withdraw()).
        $places = [];

        foreach ($this->disks->places(MediaVisibility::Public) as $disk) {
            array_push($places, ...array_map(fn (string $directory): array => [$disk, $directory], array_values(config('media.directories'))));
        }

        foreach ($this->disks->places(MediaVisibility::Private) as $disk) {
            array_push($places, [$disk, (string) config('media.directories.originals')], [$disk, MediaLifecycleService::WITHDRAWN_DIRECTORY]);
        }

        // One disk serving both is scanned once.
        $places = array_values(array_unique($places, SORT_REGULAR));

        $candidates = [];

        foreach ($places as [$disk, $directory]) {
            foreach ($this->storage->allFiles($disk, $directory) as $path) {
                if (array_any($this->keys($disk, $path), fn (string $key): bool => isset($known[$key]))) {
                    continue;
                }

                $location = new MediaLocation($disk, $path);

                try {
                    $modified = $this->storage->lastModified($location);
                } catch (MediaStorageException $exception) {
                    // Gone since the listing — deleted by a concurrent purge:
                    // nothing left to consider. Any other failure is real.
                    if (! $this->storage->exists($location)) {
                        continue;
                    }

                    throw $exception;
                }

                if ($modified <= $cutoff) {
                    $candidates[] = $location;
                }
            }
        }

        return $candidates;
    }

    /**
     * @return array<string, true> a set of keys(), including
     *                             soft-deleted-but-still-within-grace
     *                             assets — those legitimately still own
     *                             their file and must never be
     *                             misclassified as orphans.
     */
    private function knownLocations(): array
    {
        $known = [];

        // chunkById(), not chunk(): chunk()'s LIMIT/OFFSET pagination can
        // skip rows outright if the table is being inserted into
        // concurrently while this scans (a real possibility — uploads keep
        // happening while an orphan scan runs), which would misclassify a
        // legitimately-owned, just-skipped file as an orphan. chunkById()'s
        // cursor-based "WHERE id > lastId" pagination doesn't have that
        // failure mode. Both queries need `id` selected for the cursor.
        MediaAsset::withTrashed()->select('id', 'disk', 'path')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$known): void {
                foreach ($rows as $row) {
                    $known += array_fill_keys($this->keys($row->disk, $row->path), true);
                }
            });

        MediaVariant::query()->select('id', 'disk', 'path')->orderBy('id')
            ->chunkById(500, function ($rows) use (&$known): void {
                foreach ($rows as $row) {
                    $known += array_fill_keys($this->keys($row->disk, $row->path), true);
                }
            });

        // A processed video's original, still kept: its location is in
        // metadata, not in a path column.
        MediaAsset::withTrashed()->select('id', 'disk', 'path', 'metadata')->where('media_type', '!=', MediaType::Image)->orderBy('id')
            ->chunkById(500, function ($rows) use (&$known): void {
                foreach ($rows as $row) {
                    $original = VideoOriginal::of($row);

                    if ($original !== null) {
                        $known += array_fill_keys($this->keys($original->disk, $original->path), true);
                    }
                }
            });

        return $known;
    }

    /**
     * What a file is known by: whether anybody may fetch it, and its path, so
     * that a row protects the same file wherever the site has it. By both when
     * one disk serves the public and the closed files.
     *
     * @return non-empty-list<string>
     */
    private function keys(string $disk, string $path): array
    {
        $kinds = array_keys(array_filter([
            MediaVisibility::Public->value => $this->disks->isPublic($disk),
            MediaVisibility::Private->value => $this->disks->isPrivate($disk),
        ]));

        return array_map(fn (string $kind): string => "{$kind}\0{$path}", $kinds === [] ? [$disk] : $kinds);
    }
}
