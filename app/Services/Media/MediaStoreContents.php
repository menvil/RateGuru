<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\FileAttributes;
use RuntimeException;

/**
 * What a store has, read by listing its two places: a thousand files a
 * request, where asking for each file would be one. The media's own
 * directory alone, which every media path is in.
 */
final readonly class MediaStoreContents
{
    private const string DIRECTORY = 'media';

    /** Stored this lately, a file may be ahead of its row: an upload, or a picture whose hiding is just moving it. */
    private const int SETTLES_IN_SECONDS = 3600;

    public function __construct(
        private MediaDisks $disks,
    ) {}

    /**
     * Whether a file that no row names may be judged left over. A job that
     * read the settings before the site moved goes on storing where the site
     * was then, and names what it stored only when it has it all.
     */
    public static function hasSettled(int $storedAt): bool
    {
        return $storedAt <= now()->getTimestamp() - self::SETTLES_IN_SECONDS;
    }

    /** @return array{public: array<string, array{int, int}>, private: array<string, array{int, int}>} a file's path => its length and when it was stored */
    public function of(MediaStoreProvider $provider): array
    {
        return [
            'public' => $this->in($provider, MediaVisibility::Public),
            'private' => $this->in($provider, MediaVisibility::Private),
        ];
    }

    /** @return array<string, array{int, int}> */
    private function in(MediaStoreProvider $provider, MediaVisibility $visibility): array
    {
        $disk = $this->disks->at($provider, $visibility);

        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('This disk cannot be listed.');
        }

        $files = [];

        foreach ($disk->getDriver()->listContents(self::DIRECTORY, true) as $item) {
            if ($item instanceof FileAttributes) {
                $files[$item->path()] = [(int) ($item->fileSize() ?? $disk->size($item->path())), (int) ($item->lastModified() ?? $disk->lastModified($item->path()))];
            }
        }

        return $files;
    }
}
