<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;

/**
 * Whether a store has every file the site's rows name, each as long as its
 * row says: what has to be true before the site keeps its media there, and
 * what a copy of the media is held to.
 */
final readonly class MediaStoreComparison
{
    public function __construct(
        private MediaDisks $disks,
        private MediaStoreContents $contents,
    ) {}

    public function with(MediaStoreProvider $provider): MediaStoreDifference
    {
        $there = $this->contents->of($provider);
        $extra = $there;
        [$files, $missing, $different, $first] = [0, 0, 0, null];

        foreach (MediaFiles::all() as $file) {
            $files++;
            $place = $this->disks->isPublic($file->location->disk) ? 'public' : 'private';
            [$bytes] = $there[$place][$file->location->path] ?? [null];
            unset($extra[$place][$file->location->path]);

            if ($bytes === null) {
                $missing++;
                $first ??= $file->location->path;
            } elseif ($file->bytes !== null && $bytes !== $file->bytes) {
                $different++;
                $first ??= $file->location->path;
            }
        }

        $leftOver = array_filter([...array_values($extra['public']), ...array_values($extra['private'])], fn (array $file): bool => MediaStoreContents::hasSettled($file[1]));

        return new MediaStoreDifference($files, $missing, $different, count($leftOver), $first);
    }
}
