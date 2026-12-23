<?php

namespace App\Console\Commands;

use App\Services\Media\MediaRowNames;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Has media rows name the store the site keeps its media at, or, with
 * --back, this server's own disks as before (docs/architecture/media.md,
 * "Moving between stores"). No file moves and nothing visitors see changes.
 */
final class MediaNameByStoreCommand extends Command
{
    protected $signature = 'media:name-by-store {--back : Name this server’s own disks again}';

    protected $description = 'Have media rows name the site’s store, so that moving between stores changes none of them.';

    public function handle(MediaRowNames $names): int
    {
        try {
            $this->option('back') ? $names->byServer() : $names->byStore();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $left = $names->left();
        $this->info($this->option('back') ? 'Rows name this server’s own disks again.' : "Rows name the site’s store; {$left} still name this server’s disks".($left > 0 ? ', written meanwhile: run it again.' : '.'));

        return self::SUCCESS;
    }
}
