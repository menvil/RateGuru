<?php

namespace App\Support\StudioAi;

use App\Models\StudioSampleImport;
use App\Support\Observability\DomainLogger;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where a file given to the sample library waits to be read: the private
 * `local` disk (storage/app/private/studio-samples/…), never a public one and
 * never the media library — it is no media, nothing serves it, and it is
 * deleted the moment its import is read, saved, discarded or fails.
 *
 * Those deletions follow the commit that lets go of the file, so a worker
 * that dies in between, or a disk that refuses, leaves a file no import
 * points at: a refusal is logged, and prune() — run by the scheduler
 * (`studio:prune-sample-files`) — deletes every file of the directory no
 * import points at once it is old enough that no request can still be about
 * to write its import.
 */
final class StudioSampleFileStore
{
    public const DIRECTORY = 'studio-samples';

    public function __construct(private readonly DomainLogger $logger) {}

    /** Stores the file under a name of its own; returns its path, or null when the disk refused it. */
    public function put(StudioSampleFile $file): ?string
    {
        $path = self::DIRECTORY.'/'.Str::uuid()->toString().'.'.$file->extension();

        return $this->disk()->put($path, $file->bytes) ? $path : null;
    }

    /** The stored bytes, or null when the file is gone — or was never the library's. */
    public function read(?string $path): ?string
    {
        if (! is_string($path) || ! $this->isOurs($path) || ! $this->disk()->exists($path)) {
            return null;
        }

        return $this->disk()->get($path);
    }

    /**
     * Deletes the file, when there is one; a file already gone is no failure.
     * One the disk refuses to delete is logged, and left to prune().
     */
    public function delete(?string $path): void
    {
        if (! is_string($path) || ! $this->isOurs($path) || $this->disk()->delete($path) || ! $this->disk()->exists($path)) {
            return;
        }

        $this->logger->warning('studio.sample_import.file_not_deleted', ['path' => $path]);
    }

    /**
     * Deletes every file of the directory no import points at, last written
     * before $before; returns how many.
     */
    public function prune(CarbonInterface $before): int
    {
        $referenced = array_flip(StudioSampleImport::query()->whereNotNull('file_path')->pluck('file_path')->all());
        $pruned = 0;

        foreach ($this->disk()->files(self::DIRECTORY) as $path) {
            if (isset($referenced[$path]) || ! $this->isOurs($path) || $this->disk()->lastModified($path) >= $before->getTimestamp()) {
                continue;
            }

            if ($this->disk()->delete($path)) {
                $pruned++;
            } else {
                $this->logger->warning('studio.sample_import.file_not_deleted', ['path' => $path]);
            }
        }

        return $pruned;
    }

    /** Whether the path is one put() wrote: in the directory, named by a uuid. */
    private function isOurs(string $path): bool
    {
        return preg_match('#\A'.self::DIRECTORY.'/[0-9a-f-]{36}\.[a-z]{2,8}\z#', $path) === 1;
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
