<?php

namespace App\Console\Commands;

use App\Enums\MediaStoreProvider;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStoreComparison;
use App\Services\Media\MediaStoreCopier;
use Illuminate\Console\Command;
use Throwable;

/**
 * Copies the site's media to a connected store, or back to this server, and
 * says what is still missing there (docs/architecture/media.md, "Moving
 * between stores"). Changes nothing visitors see.
 */
final class MediaStoreCopyCommand extends Command
{
    protected $signature = 'media:copy-to
        {store : Where to: server, r2, bunny or b2}
        {--compare : Only say what is missing there}
        {--seconds=3000 : No file is started after this many seconds; the next run goes on}';

    protected $description = 'Copy every media file a store does not have yet to it.';

    public function handle(MediaStoreCopier $copier, MediaStoreComparison $comparison): int
    {
        $store = MediaStoreProvider::tryFrom((string) $this->argument('store'));

        if ($store === null) {
            $this->error('No such store. Name one of: server, r2, bunny, b2.');

            return self::INVALID;
        }

        if (! $this->option('compare')) {
            $outcome = $copier->copyTo($store, microtime(true) + max(1, (int) $this->option('seconds')), function (MediaLocation $file, ?Throwable $problem): void {
                if ($problem !== null) {
                    $this->warn("{$file->disk}:{$file->path}: {$problem->getMessage()}");
                }
            });
            $this->info("Copied {$outcome->copied} files to {$store->label()}; {$outcome->failed} would not go.".($outcome->finished ? '' : ' Stopped before the last one: run it again.'));
        }

        $left = $comparison->with($store);
        $this->info("{$store->label()} has ".($left->files - $left->missing - $left->different)." of the site’s {$left->files} files; {$left->missing} are missing, {$left->different} are of another length.".($left->first !== null ? " The first: {$left->first}." : ''));

        return $left->isNone() ? self::SUCCESS : self::FAILURE;
    }
}
