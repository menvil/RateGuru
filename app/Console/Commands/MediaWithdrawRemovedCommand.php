<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Models\Post;
use App\Services\Media\MediaDisks;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaReferenceChecker;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Keeps the pictures of posts that left the site — hidden by a moderator, their
 * removal perhaps finalised, rejected, or deleted by their author — off the
 * public disk, and puts back those of posts restored (MediaLifecycleService::withdraw() and
 * reinstate()): those decided before pictures moved at once, and those whose
 * move failed or found the picture locked — and, for a month after a move,
 * deletes a public copy the move could not. A picture something else still
 * shows stays, and is asked about again next time. Scheduled daily.
 */
final class MediaWithdrawRemovedCommand extends Command
{
    /** How long a moved picture's public copy, should its deletion have failed, is tried again. */
    private const int RETRY_DAYS = 30;

    protected $signature = 'media:withdraw-removed';

    protected $description = 'Move the pictures of posts taken out of view off the public disk, and those of restored posts back';

    public function handle(MediaLifecycleService $media, MediaDisks $disks): int
    {
        [$moved, $left, $failed] = [0, 0, 0];

        // Still on the public disk, or moved within the month, its public copy perhaps left behind by a failed deletion.
        $assets = MediaAsset::withTrashed()
            ->where(fn (Builder $query) => $query->whereNotIn('disk', $disks->privateNames())
                ->orWhere(fn (Builder $withdrawn) => $withdrawn->where('path', 'like', MediaLifecycleService::WITHDRAWN_DIRECTORY.'/%')->where('updated_at', '>=', now()->subDays(self::RETRY_DAYS))))
            ->whereIn('id', Post::withTrashed()->whereIn('status', MediaReferenceChecker::REMOVED)->whereNotNull('image_asset_id')->select('image_asset_id'));

        $assets->lazyById(100)->each(function (MediaAsset $asset) use ($media, $disks, &$moved, &$left, &$failed): void {
            try {
                $public = ! $disks->isPrivate($asset->disk);
                // Of one already moved the site's own store alone: what a copy still has the night's comparison takes away.
                $off = $media->withdraw($asset, copiesToo: $public);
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

        // Withdrawn, and shown again: a restored post whose picture did not move back.
        $restored = 0;
        $back = MediaAsset::withTrashed()
            ->whereIn('disk', $disks->privateNames())
            ->where('path', 'like', MediaLifecycleService::WITHDRAWN_DIRECTORY.'/%')
            ->whereIn('id', Post::query()->whereNotIn('status', MediaReferenceChecker::REMOVED)->whereNotNull('image_asset_id')->select('image_asset_id'));

        $back->lazyById(100)->each(function (MediaAsset $asset) use ($media, &$restored, &$failed): void {
            try {
                if ($media->reinstate($asset)) {
                    $restored++;
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        });

        $this->info("Moved {$moved} picture(s) off the public disk and {$restored} back onto it; left {$left} something else still shows, a purge holds or a public copy would not delete.");

        if ($failed > 0) {
            $this->error("{$failed} picture(s) could not be moved; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
