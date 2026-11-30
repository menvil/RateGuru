<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\Post;
use App\Services\Media\MediaLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Takes off the public disk the picture of every post whose removal a
 * moderator finalised and whose picture is still there
 * (MediaLifecycleService::withdraw()): those finalised before pictures were
 * taken off at once, and those whose move failed or found the picture
 * locked — and, for a month after a move, deletes a public copy the move
 * could not. A picture something else still shows stays, and is asked about
 * again next time. Scheduled daily.
 */
final class MediaWithdrawRemovedCommand extends Command
{
    /** How long a moved picture's public copy, should its deletion have failed, is tried again. */
    private const int RETRY_DAYS = 30;

    protected $signature = 'media:withdraw-removed';

    protected $description = 'Move the pictures of posts whose removal was finalised off the public disk';

    public function handle(MediaLifecycleService $media): int
    {
        $private = (string) config('media.disks.private');
        [$moved, $left, $failed] = [0, 0, 0];

        // Still on the public disk, or moved within the month, its public copy perhaps left behind by a failed deletion.
        $assets = MediaAsset::withTrashed()
            ->where(fn (Builder $query) => $query->where('disk', '!=', $private)
                ->orWhere(fn (Builder $withdrawn) => $withdrawn->where('path', 'like', MediaLifecycleService::WITHDRAWN_DIRECTORY.'/%')->where('updated_at', '>=', now()->subDays(self::RETRY_DAYS))))
            ->whereIn('id', Post::withTrashed()->whereNotNull('moderation_removed_at')->whereNotNull('image_asset_id')->select('image_asset_id'));

        $assets->lazyById(100)->each(function (MediaAsset $asset) use ($media, $private, &$moved, &$left, &$failed): void {
            try {
                $public = $asset->disk !== $private;
                $off = $media->withdraw($asset);
                match (true) {
                    $off && $public => $moved++,
                    ! $off => $left++,
                    default => null,
                };
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        });

        $this->info("Moved {$moved} picture(s) off the public disk; left {$left} something else still shows, a purge holds or a public copy would not delete.");

        if ($failed > 0) {
            $this->error("{$failed} picture(s) could not be moved; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
