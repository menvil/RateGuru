<?php

namespace App\Support\StudioAi;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where a file given to the sample library waits to be read: the private
 * `local` disk (storage/app/private/studio-samples/…), never a public one and
 * never the media library — it is no media, nothing serves it, and it is
 * deleted the moment its import is read, saved, discarded or fails.
 */
final class StudioSampleFileStore
{
    public const DIRECTORY = 'studio-samples';

    /** Stores the file under a name of its own; returns its path, or null when the disk refused it. */
    public function put(StudioSampleFile $file): ?string
    {
        $path = self::DIRECTORY.'/'.Str::uuid()->toString().'.'.$file->extension();

        return $this->disk()->put($path, $file->bytes) ? $path : null;
    }

    /** The stored bytes, or null when the file is gone — or was never the library's. */
    public function read(?string $path): ?string
    {
        if (! $this->isOurs($path) || ! $this->disk()->exists($path)) {
            return null;
        }

        return $this->disk()->get($path);
    }

    /** Deletes the file, when there is one; a file already gone is no failure. */
    public function delete(?string $path): void
    {
        if ($this->isOurs($path)) {
            $this->disk()->delete($path);
        }
    }

    /** @phpstan-assert-if-true string $path */
    private function isOurs(?string $path): bool
    {
        return is_string($path) && preg_match('#\A'.self::DIRECTORY.'/[0-9a-f-]{36}\.[a-z]{2,8}\z#', $path) === 1;
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
