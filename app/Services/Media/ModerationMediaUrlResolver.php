<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;

/**
 * Media addresses for moderation pages: every public file at its usual
 * address, and a file withdrawn from the public disk — the picture of a post
 * a moderator took out of view (MediaLifecycleService::withdraw()) — at the
 * moderation address that serves it to moderators alone
 * (WithdrawnMediaController). A moderator deciding whether to restore a
 * hidden post still sees what it shows; nobody else does.
 */
final readonly class ModerationMediaUrlResolver implements MediaUrlResolver
{
    public function __construct(
        private MediaUrlResolver $public,
    ) {}

    public function publicUrl(MediaLocation $location, MediaVisibility $visibility): string
    {
        return $this->withdrawnUrl($location) ?? $this->public->publicUrl($location, $this->visibilityOf($location, $visibility));
    }

    public function publicUrlOrNull(?MediaLocation $location, ?MediaVisibility $visibility): ?string
    {
        if ($location === null) {
            return $this->public->publicUrlOrNull(null, $visibility);
        }

        return $this->withdrawnUrl($location) ?? $this->public->publicUrlOrNull($location, $this->visibilityOf($location, $visibility));
    }

    /**
     * A file on the public disk answers at its public address whatever its
     * asset says — a variant a run wrote there after the picture was
     * withdrawn, until the sweep moves it too — so a moderator sees it there
     * rather than nothing, or an error.
     */
    private function visibilityOf(MediaLocation $location, ?MediaVisibility $visibility): ?MediaVisibility
    {
        return $location->disk === (string) config('media.disks.public') ? MediaVisibility::Public : $visibility;
    }

    private function withdrawnUrl(MediaLocation $location): ?string
    {
        return $location->disk === (string) config('media.disks.private') && str_starts_with($location->path, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/')
            ? route('moderation.withdrawn-media', ['path' => $location->path])
            : null;
    }
}
