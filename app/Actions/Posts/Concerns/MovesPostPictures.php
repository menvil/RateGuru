<?php

namespace App\Actions\Posts\Concerns;

use App\Jobs\ReconcilePostPictureJob;
use App\Models\Post;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes a post's picture off the public disk when the post leaves the site —
 * a moderator took it out of view, or its author deleted it — and puts it back
 * when the post returns
 * (ReconcilePostPictureJob: MediaLifecycleService::withdraw() and
 * reinstate()).
 *
 * Queued once the decision commits — the outermost transaction, should the
 * action run inside one — so a rolled-back decision moves nothing, and the
 * decision never waits on the files: the job brings the picture to where the
 * post as it then stands says it belongs, and tries again while it cannot
 * yet; the daily media:withdraw-removed settles whatever is left.
 *
 * A queue that refuses the job is reported and goes no further: the decision
 * has committed, and a moderator working through many posts at once goes on
 * to the next one. The daily sweep settles that picture too.
 */
trait MovesPostPictures
{
    private function reconcilePictureAfterCommit(Post $post): void
    {
        if ($post->image_asset_id === null) {
            return;
        }

        $assetId = (int) $post->image_asset_id;

        // Queued from the commit itself, so a refusal is caught here rather than thrown out of the transaction's end.
        DB::afterCommit(function () use ($assetId): void {
            try {
                ReconcilePostPictureJob::dispatch($assetId);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
