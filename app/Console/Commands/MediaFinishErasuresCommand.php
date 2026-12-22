<?php

namespace App\Console\Commands;

use App\Models\MediaErasure;
use App\Services\Media\MediaEraser;
use Illuminate\Console\Command;

/**
 * Deletes the files of erased pictures and videos that could not be deleted
 * when they were erased (MediaEraser::finish()): a disk that did not answer,
 * or a file another process was moving.
 */
final class MediaFinishErasuresCommand extends Command
{
    protected $signature = 'media:finish-erasures';

    protected $description = 'Delete the files of erased pictures and videos that are still there.';

    public function handle(MediaEraser $eraser): int
    {
        [$finished, $left] = [0, 0];

        MediaErasure::query()->whereNull('finished_at')->lazyById(100)->each(function (MediaErasure $erasure) use ($eraser, &$finished, &$left): void {
            $eraser->finish($erasure) ? $finished++ : $left++;
        });

        $this->info("Finished {$finished} erasures; {$left} still have files to delete.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
