<?php

namespace App\Actions\Moderation\Concerns;

use App\Jobs\ReconcilePostPictureJob;
use App\Models\Post;

/**
 * Takes a post's picture off the public disk when a moderator takes the post
 * out of view, and puts it back when the post returns
 * (ReconcilePostPictureJob: MediaLifecycleService::withdraw() and
 * reinstate()).
 *
 * Queued once the decision commits — the outermost transaction, should the
 * action run inside one — so a rolled-back decision moves nothing, and the
 * decision never waits on the files: the job brings the picture to where the
 * post as it then stands says it belongs, and tries again while it cannot
 * yet; the daily media:withdraw-removed settles whatever is left.
 */
trait MovesPostPictures
{
    private function reconcilePictureAfterCommit(Post $post): void
    {
        if ($post->image_asset_id !== null) {
            ReconcilePostPictureJob::dispatch((int) $post->image_asset_id);
        }
    }
}
