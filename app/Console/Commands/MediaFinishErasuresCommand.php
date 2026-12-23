<?php

namespace App\Console\Commands;

use App\Enums\ModerationActionType;
use App\Models\MediaErasure;
use App\Models\ModerationLog;
use App\Services\Media\MediaEraser;
use App\Services\Posts\ErasedPostTraces;
use Illuminate\Console\Command;

/**
 * Deletes the files of erased pictures and videos that could not be deleted
 * when they were erased (MediaEraser::finish()): a disk that did not answer,
 * or a file another process was moving. And what was still being written of
 * their posts as they went (ErasedPostTraces), for a day after.
 */
final class MediaFinishErasuresCommand extends Command
{
    protected $signature = 'media:finish-erasures';

    protected $description = 'Delete the files of erased pictures and videos that are still there.';

    public function handle(MediaEraser $eraser, ErasedPostTraces $traces): int
    {
        ModerationLog::query()->where('action', ModerationActionType::ErasePost)->where('created_at', '>', now()->subDay())->lazyById(100)
            ->each(function (ModerationLog $log) use ($traces): void {
                $erased = $log->getAttribute('metadata');
                $traces->forget($erased['post_ids'] ?? [], $erased['media_asset_ids'] ?? []);
            });

        [$finished, $left] = [0, 0];

        MediaErasure::query()->whereNull('finished_at')->lazyById(100)->each(function (MediaErasure $erasure) use ($eraser, &$finished, &$left): void {
            $eraser->finish($erasure) ? $finished++ : $left++;
        });

        $this->info("Finished {$finished} erasures; {$left} still have files to delete.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
