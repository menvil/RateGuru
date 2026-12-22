<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Services\Media\Exceptions\MediaIsNotPublicException;
use App\Services\Media\Exceptions\MediaUrlResolutionException;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Filesystem\FilesystemManager;
use Throwable;

final class FilesystemMediaUrlResolver implements MediaUrlResolver
{
    public function __construct(
        private readonly FilesystemManager $filesystem,
    ) {}

    public function publicUrl(MediaLocation $location, MediaVisibility $visibility): string
    {
        if ($visibility !== MediaVisibility::Public) {
            throw MediaIsNotPublicException::forLocation($location);
        }

        return $this->resolveUrl($location);
    }

    public function publicUrlOrNull(?MediaLocation $location, ?MediaVisibility $visibility): ?string
    {
        if ($location === null || $visibility !== MediaVisibility::Public) {
            return null;
        }

        return $this->resolveUrl($location);
    }

    /**
     * A file on the public disk is at the site's media address when it has
     * one, under the same path; every other disk builds its own address.
     */
    private function resolveUrl(MediaLocation $location): string
    {
        // Read through the container each time: this resolver outlives a request on a worker, the settings do not.
        $address = $location->disk === (string) config('media.disks.public')
            ? app(ProjectSettingsManager::class)->current()->mediaUrl()
            : null;

        if ($address !== null) {
            return $address.'/'.$location->path;
        }

        try {
            return $this->filesystem->disk($location->disk)->url($location->path);
        } catch (Throwable $exception) {
            throw MediaUrlResolutionException::forDisk($location->disk, $location->path, $exception);
        }
    }
}
