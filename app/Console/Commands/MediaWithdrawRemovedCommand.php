<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\Post;
use App\Services\Media\MediaLifecycleService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Takes off the public disk the picture of every post whose removal a
 * moderator finalised and whose picture is still there
 * (MediaLifecycleService::withdraw()): those finalised before pictures were
 * taken off at once, and those whose move failed or found the picture
 * locked. A picture something else still shows stays, and is asked about
 * again next time. Scheduled daily.
 */
final class MediaWithdrawRemovedCommand extends Command
{
    protected $signature = 'media:withdraw-removed';

    protected $description = 'Move the pictures of posts whose removal was finalised off the public disk';

    public function handle(MediaLifecycleService $media): int
    {
        $private = (string) config('media.disks.private');
        [$moved, $left, $failed] = [0, 0, 0];

        $assets = MediaAsset::withTrashed()
            ->where('disk', '!=', $private)
            ->whereIn('id', Post::withTrashed()->whereNotNull('moderation_removed_at')->whereNotNull('image_asset_id')->select('image_asset_id'));

        $assets->lazyById(100)->each(function (MediaAsset $asset) use ($media, &$moved, &$left, &$failed): void {
            try {
                $media->withdraw($asset) ? $moved++ : $left++;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        });

        $this->info("Moved {$moved} picture(s) off the public disk; left {$left} something else still shows or a purge holds.");

        if ($failed > 0) {
            $this->error("{$failed} picture(s) could not be moved; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
