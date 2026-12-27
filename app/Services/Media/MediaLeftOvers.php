<?php

namespace App\Services\Media;

/**
 * Of what a store has, what the site has no more: told every file the rows
 * name, it holds the rest. One stored lately may be ahead of its row and is
 * not counted (MediaStoreContents::hasSettled()) — but the open copy of a
 * picture whose row says it is hidden is, however new: it must not be open.
 */
final class MediaLeftOvers
{
    /** @var array<string, true> the open paths of what is hidden */
    private array $closed = [];

    /** @param  array{public: array<string, array{int, int}>, private: array<string, array{int, int}>}  $there */
    public function __construct(
        private readonly MediaDisks $disks,
        private array $there,
    ) {}

    public function named(MediaFile $file): void
    {
        $isPublic = $this->disks->isPublic($file->location->disk);
        $hidden = MediaLifecycleService::WITHDRAWN_DIRECTORY.'/';
        unset($this->there[$isPublic ? 'public' : 'private'][$file->location->path]);

        if (! $isPublic && str_starts_with($file->location->path, $hidden)) {
            $this->closed[substr($file->location->path, strlen($hidden))] = true;
        }
    }

    /** @return array{public: list<string>, private: list<string>} */
    public function paths(): array
    {
        $left = fn (string $place): array => array_map(strval(...), array_keys(array_filter(
            $this->there[$place],
            fn (array $file, string|int $path): bool => MediaStoreContents::hasSettled($file[1]) || ($place === 'public' && isset($this->closed[$path])),
            ARRAY_FILTER_USE_BOTH,
        )));

        return ['public' => $left('public'), 'private' => $left('private')];
    }
}
