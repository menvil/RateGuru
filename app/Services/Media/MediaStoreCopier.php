<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use App\Models\MediaErasure;
use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Copies to a store every file the site's rows name that it does not have,
 * from another. Nothing is written over at either, and nothing deleted where
 * they are copied from: a file already there with its row's length is passed by, so
 * a run cut short is simply run again. What is read is held to the row's
 * fingerprint before it is stored, so a damaged file is told of, never copied.
 *
 * What was hidden, erased or purged since it was copied is taken away from the
 * store first: it would be open to everybody again once the site keeps its
 * media there.
 */
final readonly class MediaStoreCopier
{
    /** More copies of what the site has no more than this, and than one in twenty, is a mistake to look at, not to act on. */
    private const int REMOVED_AT_ONCE = 200;

    /** This many in a row that would not go is a store that does not answer, not that many bad files. */
    private const int FAILURES_IN_A_ROW = 10;

    public function __construct(
        private MediaDisks $disks,
        private MediaStoreContents $contents,
    ) {}

    /**
     * @param  float  $until  no file is begun after it (microtime)
     * @param  (Closure(MediaLocation, ?Throwable): void)|null  $told  after each file: what became of it
     */
    public function copy(MediaStoreProvider $from, MediaStoreProvider $to, float $until, ?Closure $told = null): MediaCopyOutcome
    {
        $there = $this->contents->of($to);
        [$source, $target] = [$this->placesOf($from), $this->placesOf($to)];
        $removed = $this->takeAway($to, $target, $there);
        [$copied, $failed, $inARow] = [0, 0, 0];

        foreach (MediaFiles::all() as $file) {
            $place = $this->disks->isPublic($file->location->disk) ? 'public' : 'private';
            $bytes = $there[$place][$file->location->path] ?? null;

            if ($bytes !== null && ($file->bytes === null || $bytes === $file->bytes)) {
                continue;
            }

            if (microtime(true) >= $until) {
                return new MediaCopyOutcome($copied, $failed, $removed, finished: false);
            }

            try {
                if ($bytes !== null) {
                    throw new RuntimeException("There is another file at the store under this name, {$bytes} bytes long where {$file->bytes} are expected.");
                }

                $this->copyFile($file, $source[$place], $target[$place], $place === 'public');
                [$copied, $inARow] = [$copied + 1, 0];
                $told !== null && $told($file->location, null);
            } catch (Throwable $exception) {
                $failed++;
                $told !== null && $told($file->location, $exception);

                if (++$inARow >= self::FAILURES_IN_A_ROW) {
                    return new MediaCopyOutcome($copied, $failed, $removed, finished: false);
                }
            }
        }

        return new MediaCopyOutcome($copied, $failed, $removed, finished: true);
    }

    /**
     * @param  array{public: Filesystem, private: Filesystem}  $target
     * @param  array{public: array<string, int>, private: array<string, int>}  $there
     */
    private function takeAway(MediaStoreProvider $to, array $target, array $there): int
    {
        $gone = $this->inUse($to) ? $this->hiddenOrErased($there) : $this->unnamed($there);
        $count = count($gone['public']) + count($gone['private']);

        if ($count > max(self::REMOVED_AT_ONCE, intdiv(count($there['public']) + count($there['private']), 20))) {
            throw new RuntimeException("{$to->label()} has {$count} files the site has no more, too many to take away unasked. Look at what they are first.");
        }

        foreach ($gone as $place => $paths) {
            foreach ($paths as $path) {
                if (! $target[$place]->delete($path)) {
                    throw new RuntimeException("A copy of what the site has no more could not be taken away: {$path}.");
                }
            }
        }

        return $count;
    }

    private function inUse(MediaStoreProvider $provider): bool
    {
        return (app(ProjectSettingsManager::class)->current()->mediaStore() ?? MediaStoreProvider::Server) === $provider;
    }

    /**
     * What no row names, at a store the site does not keep its media at: only
     * a copy is there, so nothing can be on its way.
     *
     * @param  array{public: array<string, int>, private: array<string, int>}  $there
     * @return array{public: list<string>, private: list<string>}
     */
    private function unnamed(array $there): array
    {
        foreach (MediaFiles::all() as $file) {
            unset($there[$this->disks->isPublic($file->location->disk) ? 'public' : 'private'][$file->location->path]);
        }

        return ['public' => array_map(strval(...), array_keys($there['public'])), 'private' => array_map(strval(...), array_keys($there['private']))];
    }

    /**
     * At the store the site keeps its media at now, a file no row names yet
     * may be an upload on its way. So only what is known to be gone: the open
     * copy of what is hidden, and what was erased.
     *
     * @param  array{public: array<string, int>, private: array<string, int>}  $there
     * @return array{public: list<string>, private: list<string>}
     */
    private function hiddenOrErased(array $there): array
    {
        $gone = ['public' => [], 'private' => []];
        $hidden = MediaLifecycleService::WITHDRAWN_DIRECTORY.'/';

        foreach (MediaFiles::all() as $file) {
            $open = Str::after($file->location->path, $hidden);

            if ($open !== $file->location->path && isset($there['public'][$open])) {
                $gone['public'][] = $open;
            }
        }

        foreach (MediaErasure::query()->where('requested_at', '>', now()->subDays(30))->lazyById(100) as $erasure) {
            foreach ($erasure->locations() as $file) {
                $place = $this->disks->isPublic($file->disk) ? 'public' : 'private';

                if (isset($there[$place][$file->path])) {
                    $gone[$place][] = $file->path;
                }
            }
        }

        return ['public' => array_values(array_unique($gone['public'])), 'private' => array_values(array_unique($gone['private']))];
    }

    /** @return array{public: Filesystem, private: Filesystem} */
    private function placesOf(MediaStoreProvider $provider): array
    {
        return ['public' => $this->disks->at($provider, MediaVisibility::Public), 'private' => $this->disks->at($provider, MediaVisibility::Private)];
    }

    private function copyFile(MediaFile $file, Filesystem $from, Filesystem $to, bool $isPublic): void
    {
        $local = tempnam(sys_get_temp_dir(), 'rg-media-copy-');

        if ($local === false) {
            throw new RuntimeException('Could not make a temporary file to copy a media file through.');
        }

        try {
            $read = $from->readStream($file->location->path) ?? throw new RuntimeException('The file is not there.');
            $kept = fopen($local, 'wb');

            // A download that breaks off ends like a whole one: only the length tells.
            if ($kept === false || stream_copy_to_stream($read, $kept) !== $from->size($file->location->path)) {
                throw new RuntimeException('The file could not be read to its end.');
            }

            fclose($kept);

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
            foreach ([$read ?? null, $kept ?? null, $stream ?? null] as $open) {
                if (is_resource($open)) {
                    fclose($open);
                }
            }

            @unlink($local);
        }
    }
}
