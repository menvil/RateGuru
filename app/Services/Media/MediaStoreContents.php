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

    public function __construct(
        private MediaDisks $disks,
    ) {}

    /** @return array{public: array<string, int>, private: array<string, int>} a file's path => its length */
    public function of(MediaStoreProvider $provider): array
    {
        return [
            'public' => $this->in($provider, MediaVisibility::Public),
            'private' => $this->in($provider, MediaVisibility::Private),
        ];
    }

    /** @return array<string, int> */
    private function in(MediaStoreProvider $provider, MediaVisibility $visibility): array
    {
        $disk = $this->disks->at($provider, $visibility);

        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('This disk cannot be listed.');
        }

        $files = [];

        foreach ($disk->getDriver()->listContents(self::DIRECTORY, true) as $item) {
            if ($item instanceof FileAttributes) {
                $files[$item->path()] = (int) ($item->fileSize() ?? $disk->size($item->path()));
            }
        }

        return $files;
    }
}
