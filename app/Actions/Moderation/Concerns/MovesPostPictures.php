<?php

namespace App\Actions\Moderation\Concerns;

use App\Models\MediaAsset;
use App\Models\Post;
use App\Services\Media\MediaLifecycleService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes a post's picture off the public disk when a moderator takes the post
 * out of view, and puts it back when the post returns
 * (MediaLifecycleService::withdraw() and reinstate()).
 *
 * After the decision commits — the outermost transaction, should the action
 * run inside one — and best effort: finding the picture or moving it may
 * fail, the decision stands either way, and the daily media:withdraw-removed
 * moves whatever was left where it should not be.
 */
trait MovesPostPictures
{
    private function withdrawPictureAfterCommit(Post $post): void
    {
        $this->movePictureAfterCommit($post, fn (MediaLifecycleService $media, MediaAsset $asset): bool => $media->withdraw($asset));
    }

    private function reinstatePictureAfterCommit(Post $post): void
    {
        $this->movePictureAfterCommit($post, fn (MediaLifecycleService $media, MediaAsset $asset): bool => $media->reinstate($asset));
    }

    /** @param  callable(MediaLifecycleService, MediaAsset): bool  $move */
    private function movePictureAfterCommit(Post $post, callable $move): void
    {
        $assetId = $post->image_asset_id;

        if ($assetId === null) {
            return;
        }

        DB::afterCommit(function () use ($assetId, $move): void {
            try {
                $asset = MediaAsset::withTrashed()->find($assetId);

                if ($asset !== null) {
                    $move(app(MediaLifecycleService::class), $asset);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
