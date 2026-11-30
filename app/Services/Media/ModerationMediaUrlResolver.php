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
        return $this->withdrawnUrl($location) ?? $this->public->publicUrl($location, $visibility);
    }

    public function publicUrlOrNull(?MediaLocation $location, ?MediaVisibility $visibility): ?string
    {
        return ($location !== null ? $this->withdrawnUrl($location) : null) ?? $this->public->publicUrlOrNull($location, $visibility);
    }

    private function withdrawnUrl(MediaLocation $location): ?string
    {
        return $location->disk === (string) config('media.disks.private') && str_starts_with($location->path, MediaLifecycleService::WITHDRAWN_DIRECTORY.'/')
            ? route('moderation.withdrawn-media', ['path' => $location->path])
            : null;
    }
}
