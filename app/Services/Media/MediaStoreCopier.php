<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Models\MediaErasure;
use App\Models\MediaVariant;
use App\Services\Media\Exceptions\UnfitMediaFileException;
use App\Support\Settings\ProjectSettingsManager;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Copies to a store every file the site's rows name that it does not have,
 * from another. Nothing is written over at either, and nothing deleted where
 * they are copied from: a file already there with its row's length is passed
 * by, so a run cut short is simply run again. What is read is held to the
 * row's fingerprint before it is stored, so a damaged file is told of, never
 * copied.
 *
 * What was hidden, erased or purged since it was copied is taken away from the
 * store first: it would be open to everybody again once the site keeps its
 * media there.
 *
 * To the store the site keeps its media at already it brings what was stored
 * at the one before while the site was moving, and has those rows name it.
 */
final readonly class MediaStoreCopier
{
    /** More copies of what the site has no more than this, and than one in twenty, is a mistake to look at, not to act on. */
    private const int REMOVED_AT_ONCE = 200;

    /** This many in a row that would not go is a store that does not answer, not that many bad files. */
    private const int FAILURES_IN_A_ROW = 10;

    /** For how long back what was erased is looked for: longer than a move takes. */
    private const int ERASED_DAYS = 30;

    public function __construct(
        private MediaDisks $disks,
        private MediaStoreContents $contents,
        private MediaCdn $cdn,
        private MediaLifecycleService $media,
        private MediaEraser $eraser,
        private MediaRowNames $names,
    ) {}

    /**
     * @param  float  $seconds  no file is begun after so many, counted from the first one to go: listing a large store
     *                          and passing by what it has take their own time, and a run that did no more would never end
     * @param  (Closure(MediaLocation, ?Throwable): void)|null  $told  after each file: what became of it
     * @param  bool  $takeAll  whether whoever asks has looked at what is left over there, and all of it may go
     */
    public function copy(MediaStoreProvider $from, MediaStoreProvider $to, float $seconds, ?Closure $told = null, bool $takeAll = false): MediaCopyOutcome
    {
        // A row is saved a moment before others see it.
        $began = now()->subMinute();
        // As they are now: a run through several stores takes its time, and the site may have moved meanwhile.
        app(ProjectSettingsManager::class)->flush();
        $there = $this->contents->of($to);
        [$source, $target] = [$this->placesOf($from), $this->placesOf($to)];
        $inUse = $this->isInUse($to);
        [$removed, $notRemoved] = [0, null];

        try {
            $removed = $inUse ? $this->closeAgain($there) : $this->takeAway($to, $target, $there, $takeAll);
        } catch (Throwable $exception) {
            // Told of, and no reason for what is missing there to stay missing.
            $notRemoved = $exception->getMessage();
        }

        [$files, $copied, $failed, $unfit, $taken, $inARow, $until] = [0, 0, 0, 0, 0, 0, null];

        foreach (MediaFiles::all() as $file) {
            $files++;
            $isPublic = $this->disks->isPublic($file->location->disk);
            [$place, $path] = [$isPublic ? 'public' : 'private', $file->location->path];
            [$bytes] = $there[$place][$path] ?? [null];

            if ($bytes !== null && ($file->bytes === null || $bytes === $file->bytes)) {
                continue;
            }

            $until ??= microtime(true) + $seconds;

            if ($copied + $failed > 0 && microtime(true) >= $until) {
                return new MediaCopyOutcome($copied, $failed, $removed, finished: false, notRemoved: $notRemoved);
            }

            if ($bytes !== null) {
                [$failed, $taken] = [$failed + 1, $taken + 1];
                $told !== null && $told($file->location, new RuntimeException("There is another file at the store under this name, {$bytes} bytes long where {$file->bytes} are expected."));

                continue;
            }

            try {
                if (! $this->copyUnlessHidden($file, $source[$place], $target[$place], $isPublic, $to === MediaStoreProvider::Server)) {
                    continue;
                }

                [$copied, $inARow] = [$copied + 1, 0];
                $told !== null && $told($file->location, null);
            } catch (Throwable $exception) {
                $failed++;
                $exception instanceof UnfitMediaFileException ? $unfit++ : $inARow++;
                $told !== null && $told($file->location, $exception);

                if ($inARow >= self::FAILURES_IN_A_ROW) {
                    return new MediaCopyOutcome($copied, $failed, $removed, finished: false, notRemoved: $notRemoved);
                }
            }
        }

        if ($inUse && $failed === 0) {
            $this->names->ofStragglers($began);
        }

        return new MediaCopyOutcome($copied, $failed, $removed, finished: true, notRemoved: $notRemoved, files: $files, unfit: $unfit, taken: $taken);
    }

    /**
     * Copies these files alone, each asked for at the store first, where
     * listing all it has would be more. One that cannot be copied is passed
     * by: the next comparison of the whole says so.
     *
     * @param  iterable<MediaFile>  $files
     *
     * @throws Throwable what the store itself would not do
     */
    public function bring(iterable $files, MediaStoreProvider $from, MediaStoreProvider $to, float $seconds): MediaCopyOutcome
    {
        [$source, $target, $until] = [$this->placesOf($from), $this->placesOf($to), microtime(true) + $seconds];
        [$copied, $failed] = [0, 0];

        foreach ($files as $file) {
            if (microtime(true) >= $until) {
                return new MediaCopyOutcome($copied, $failed, 0, finished: false);
            }

            $isPublic = $this->disks->isPublic($file->location->disk);
            $place = $isPublic ? 'public' : 'private';

            try {
                if (self::has($target[$place], $file->location->path)) {
                    continue;
                }

                $copied += (int) $this->copyUnlessHidden($file, $source[$place], $target[$place], $isPublic, $to === MediaStoreProvider::Server);
            } catch (UnfitMediaFileException) {
                $failed++;
            }
        }

        return new MediaCopyOutcome($copied, $failed, 0, finished: true);
    }

    /**
     * What no row names, at a store the site does not keep its media at. Not
     * what was stored there lately: the site may have been there a moment ago.
     *
     * @param  array{public: Filesystem, private: Filesystem}  $target
     * @param  array{public: array<string, array{int, int}>, private: array<string, array{int, int}>}  $there
     */
    private function takeAway(MediaStoreProvider $to, array $target, array $there, bool $takeAll): int
    {
        $all = count($there['public']) + count($there['private']);

        $leftOvers = new MediaLeftOvers($this->disks, $there);

        foreach (MediaFiles::all() as $file) {
            $leftOvers->named($file);
        }

        ['public' => $public, 'private' => $private] = $leftOvers->paths();
        $count = count($public) + count($private);

        if (! $takeAll && $count > max(self::REMOVED_AT_ONCE, intdiv($all, 20))) {
            throw new RuntimeException("{$to->label()} has {$count} files the site has no more, too many to take away unasked. Look at what they are; media:copy-to with --take-away-all then takes them.");
        }

        try {
            foreach (['public' => $public, 'private' => $private] as $place => $paths) {
                foreach ($paths as $path) {
                    self::deleteFrom($target[$place], $path);
                }
            }
        } finally {
            // The media address may lead there already, its CDN with a copy of its own. Of what is gone too, should one
            // not go: the next run no longer finds it to ask for.
            $unforgotten = $this->cdn->forgetOrLater($public);
        }

        if ($unforgotten !== null) {
            throw $unforgotten;
        }

        return $count;
    }

    private static function deleteFrom(Filesystem $disk, string $path): void
    {
        if (! $disk->delete($path)) {
            throw new RuntimeException("A copy of what the site has no more could not be taken away: {$path}.");
        }
    }

    /**
     * At the store the site keeps its media at now, a file no row names yet
     * may be an upload on its way. So only what is known to be gone goes: the
     * open copy of what is hidden, and what was erased, each by what hides or
     * erases it anyway, under the picture's own lock.
     *
     * @param  array{public: array<string, array{int, int}>, private: array<string, array{int, int}>}  $there
     */
    private function closeAgain(array $there): int
    {
        $closed = 0;
        $hidden = MediaLifecycleService::WITHDRAWN_DIRECTORY.'/';

        MediaAsset::withTrashed()->with('variants')->whereIn('disk', $this->disks->privateNames())->where('path', 'like', "{$hidden}%")
            ->lazyById(200)
            ->filter(fn (MediaAsset $asset): bool => array_any([$asset, ...$asset->variants], fn (MediaAsset|MediaVariant $row): bool => isset($there['public'][Str::after((string) $row->path, $hidden)])))
            ->each(function (MediaAsset $asset) use (&$closed): void {
                $closed += $this->media->withdraw($asset) ? 1 : 0;
            });

        MediaErasure::query()->whereNotNull('finished_at')->where('requested_at', '>', now()->subDays(self::ERASED_DAYS))
            ->lazyById(100)
            ->filter(fn (MediaErasure $erasure): bool => array_any($erasure->locations(), fn (MediaLocation $file): bool => isset($there[$this->disks->isPublic($file->disk) ? 'public' : 'private'][$file->path])))
            ->each(function (MediaErasure $erasure) use (&$closed): void {
                // Not finished after all: should a file not go now either, media:finish-erasures goes on with it.
                $erasure->update(['finished_at' => null]);
                $closed += $this->eraser->finish($erasure) ? 1 : 0;
            });

        return $closed;
    }

    private function isInUse(MediaStoreProvider $provider): bool
    {
        return (app(ProjectSettingsManager::class)->current()->mediaStore() ?? MediaStoreProvider::Server) === $provider;
    }

    private function isStillNamed(MediaLocation $file): bool
    {
        $names = $this->disks->namesOf($file->disk);

        // An erased asset's row stays, with the path its file had.
        return MediaAsset::withTrashed()->whereIn('disk', $names)->where('path', $file->path)->whereNull('metadata->files_removed_at')->exists()
            || MediaVariant::query()->whereIn('disk', $names)->where('path', $file->path)->exists();
    }

    /** @return array{public: Filesystem, private: Filesystem} */
    private function placesOf(MediaStoreProvider $provider): array
    {
        return ['public' => $this->disks->at($provider, MediaVisibility::Public), 'private' => $this->disks->at($provider, MediaVisibility::Private)];
    }

    /**
     * Copies the file, unless it was hidden or erased meanwhile: the copy was
     * closed before this one came, and nobody may open it, there or in the
     * CDN. Looked at however the copying went, since a store may have taken
     * the file and failed on what was asked of it next.
     *
     * @return bool whether it is a new file there
     */
    private function copyUnlessHidden(MediaFile $file, Filesystem $from, Filesystem $to, bool $isPublic, bool $toServer): bool
    {
        $path = $file->location->path;
        $isHidden = false;

        try {
            $isNew = $this->copyFile($file, $from, $to, $isPublic, $toServer);
        } finally {
            if ($isPublic && ! $this->isStillNamed($file->location)) {
                $isHidden = true;
                self::deleteFrom($to, $path);
                $unforgotten = $this->cdn->forgetOrLater([$path]);

                if ($unforgotten !== null) {
                    throw $unforgotten;
                }
            }
        }

        return $isNew && ! $isHidden;
    }

    /** Of a cloud store asked for the file alone: exists() asks for a directory of the name too, which is another request. */
    private static function has(Filesystem $disk, string $path): bool
    {
        return $disk instanceof FilesystemAdapter ? $disk->fileExists($path) : $disk->exists($path);
    }

    /** @return bool false when it need not go: the store has it by now, stored there since it was listed */
    private function copyFile(MediaFile $file, Filesystem $from, Filesystem $to, bool $isPublic, bool $toServer): bool
    {
        $path = $file->location->path;
        $local = tempnam(sys_get_temp_dir(), 'rg-media-copy-');

        if ($local === false) {
            throw new RuntimeException('Could not make a temporary file to copy a media file through.');
        }

        try {
            if (! self::has($from, $path)) {
                return self::has($to, $path) ? false : throw new UnfitMediaFileException('The file is not there.');
            }

            $read = $from->readStream($path) ?? throw new RuntimeException('The file could not be read.');
            $kept = fopen($local, 'wb');

            // A download that breaks off ends like a whole one: only the length tells.
            if ($kept === false || stream_copy_to_stream($read, $kept) !== $from->size($path)) {
                throw new RuntimeException('The file could not be read to its end.');
            }

            fclose($kept);
            clearstatcache(true, $local);

            if ($file->bytes !== null && filesize($local) !== $file->bytes) {
                throw new UnfitMediaFileException('The file is not the one its row knows: it is '.filesize($local)." bytes long, not {$file->bytes}.");
            }

            if ($file->sha256 !== null && hash_file('sha256', $local) !== $file->sha256) {
                throw new UnfitMediaFileException('The file is not the one its row knows: its fingerprint is another.');
            }

            $stream = fopen($local, 'rb');
            // A cloud store has a file whole or not at all. A disk has what was written when the writing was cut short, so
            // there it gets its name once it is whole.
            $written = $toServer ? "{$path}.copying" : $path;

            if ($stream === false || ! $to->writeStream($written, $stream, ['visibility' => $isPublic ? 'public' : 'private'])) {
                throw new RuntimeException('The store did not take the file.');
            }

            if ($to->size($written) !== filesize($local)) {
                throw new RuntimeException('The store has a file of another length than the one it was given.');
            }

            if ($toServer && ! $to->move($written, $path)) {
                throw new RuntimeException('The file could not be given its name.');
            }

            return true;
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
