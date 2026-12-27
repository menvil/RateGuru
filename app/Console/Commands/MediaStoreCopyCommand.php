<?php

namespace App\Console\Commands;

use App\Enums\MediaStoreProvider;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStoreComparison;
use App\Services\Media\MediaStoreCopier;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Console\Command;
use RuntimeException;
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
        {--from= : Where from, when it is the store the site keeps its media at already: brings what was stored at the one before}
        {--compare : Only say what is missing there}
        {--take-away-all : Take away everything there the site has no more, however much it is}
        {--seconds=3000 : No file is started after this many seconds; the next run goes on}';

    protected $description = 'Copy every media file a store does not have yet to it.';

    public function handle(MediaStoreCopier $copier, MediaStoreComparison $comparison, ProjectSettingsManager $settings): int
    {
        $store = MediaStoreProvider::tryFrom((string) $this->argument('store'));

        if ($store === null) {
            $this->error('No such store. Name one of: server, r2, bunny, b2.');

            return self::INVALID;
        }

        $named = $this->option('from');

        if ($named !== null && MediaStoreProvider::tryFrom((string) $named) === null) {
            $this->error('No such store to copy from. Name one of: server, r2, bunny, b2.');

            return self::INVALID;
        }

        $isClean = true;

        if (! $this->option('compare')) {
            $from = MediaStoreProvider::tryFrom((string) $named) ?? $settings->current()->mediaStore() ?? MediaStoreProvider::Server;

            if ($from === $store) {
                $this->error("The site keeps its media at {$store->label()} already. Name where to copy from with --from.");

                return self::INVALID;
            }

            try {
                $outcome = $copier->copy($from, $store, max(1, (int) $this->option('seconds')), function (MediaLocation $file, ?Throwable $problem): void {
                    if ($problem !== null) {
                        $this->warn("{$file->disk}:{$file->path}: {$problem->getMessage()}");
                    }
                }, (bool) $this->option('take-away-all'));
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info("Copied {$outcome->copied} files to {$store->label()}; {$outcome->failed} would not go; {$outcome->removed} the site has no more were taken away.".($outcome->finished ? '' : ' Stopped before the last one: run it again.'));

            if ($outcome->notRemoved !== null) {
                $this->error($outcome->notRemoved);
                $isClean = false;
            }
        }

        $left = $comparison->with($store);
        $this->info("{$store->label()} has ".($left->files - $left->missing - $left->different)." of the site’s {$left->files} files; {$left->missing} are missing, {$left->different} are of another length, {$left->extra} the site has no more.".($left->first !== null ? " The first: {$left->first}." : ''));

        return $isClean && $left->isNone() && $left->extra === 0 ? self::SUCCESS : self::FAILURE;
    }
}
