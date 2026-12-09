<?php

namespace App\Console\Commands;

use App\Support\StudioAi\StudioSampleFileStore;
use Illuminate\Console\Command;

/**
 * Deletes the sample library's uploads no import points at any more — left
 * behind when a worker died, or the disk refused, between an import letting
 * go of its file and the file's deletion (StudioSampleFileStore::prune()).
 * A file younger than an hour is left alone: its import may be about to be
 * written.
 */
final class StudioPruneSampleFilesCommand extends Command
{
    /** Minutes a file no import points at is kept, in case its import is still being written. */
    public const GRACE_MINUTES = 60;

    protected $signature = 'studio:prune-sample-files';

    protected $description = 'Delete the sample library uploads no import points at.';

    public function handle(StudioSampleFileStore $files): int
    {
        $pruned = $files->prune(now()->subMinutes(self::GRACE_MINUTES));

        $this->line(sprintf('Deleted %d %s no import points at.', $pruned, $pruned === 1 ? 'upload' : 'uploads'));

        return self::SUCCESS;
    }
}
