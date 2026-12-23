<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Enums\MediaVisibility;
use Throwable;

/**
 * Whether a store has every file the site's rows name, each as long as its
 * row says: what has to be true before the site keeps its media there, and
 * what a copy of the media is held to.
 */
final readonly class MediaStoreComparison
{
    /** How many of the missing files are named. */
    private const int LACKING_AT_MOST = 100;

    public function __construct(
        private MediaDisks $disks,
        private MediaStoreContents $contents,
    ) {}

    public function with(MediaStoreProvider $provider): MediaStoreDifference
    {
        $there = $this->contents->of($provider);
        $leftOvers = new MediaLeftOvers($this->disks, $there);
        [$files, $missing, $different, $first, $lacking] = [0, 0, 0, null, []];

        foreach (MediaFiles::all() as $file) {
            $files++;
            $place = $this->disks->isPublic($file->location->disk) ? 'public' : 'private';
            [$bytes] = $there[$place][$file->location->path] ?? [null];
            $leftOvers->named($file);

            if ($bytes === null) {
                $missing++;
                $first ??= $file->location->path;

                if ($missing <= self::LACKING_AT_MOST) {
                    $lacking[] = $file->location;
                }
            } elseif ($file->bytes !== null && $bytes !== $file->bytes) {
                $different++;
                $first ??= $file->location->path;
            }
        }

        return new MediaStoreDifference($files, $missing, $different, count(array_merge(...array_values($leftOvers->paths()))), $first, $lacking);
    }

    /**
     * Whether what is missing can still be brought from the store the site is
     * at: not when it does not answer, nor when it has none of it either.
     */
    public function canStillCome(MediaStoreDifference $left, MediaStoreProvider $from): bool
    {
        if ($left->missing > count($left->lacking)) {
            // Too many to be a few uploads lost with a store: whether it answers is all that is asked.
            return $this->answers($from);
        }

        try {
            return array_any($left->lacking, fn (MediaLocation $file): bool => $this->disks->at($from, $this->disks->isPublic($file->disk) ? MediaVisibility::Public : MediaVisibility::Private)->exists($file->path));
        } catch (Throwable) {
            return false;
        }
    }

    private function answers(MediaStoreProvider $store): bool
    {
        return array_any([MediaVisibility::Public, MediaVisibility::Private], function (MediaVisibility $visibility) use ($store): bool {
            try {
                $this->disks->at($store, $visibility)->exists('media/none');

                return true;
            } catch (Throwable) {
                return false;
            }
        });
    }
}
