<?php

namespace App\Console\Commands;

use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Records the SHA-256 of the files that were stored before it was recorded as
 * they were (docs/architecture/media.md, "Fingerprints"): every ready asset,
 * a deleted one still waiting for its purge too, and every variant. A file is
 * read once: from then on its row has the fingerprint, and a run reads only
 * what has none — normally nothing, or a file that is not there.
 *
 * What a file was uploaded as cannot be told from what it was stored as, so
 * source_sha256 stays empty for these.
 */
final class MediaRecordChecksumsCommand extends Command
{
    private const int PAGE = 200;

    protected $signature = 'media:record-checksums
        {--seconds=600 : No file is started after this many seconds; the next run goes on}
        {--niceness=10 : How much lower than the site\'s this run\'s CPU priority is (0 keeps it)}';

    protected $description = 'Record the fingerprints of stored files that have none.';

    private int $recorded = 0;

    private int $missing = 0;

    private int $failed = 0;

    public function handle(MediaStorage $storage): int
    {
        // One instance serves every call of a process.
        [$this->recorded, $this->missing, $this->failed] = [0, 0, 0];
        $niceness = max(0, min(19, (int) $this->option('niceness')));

        if ($niceness > 0 && function_exists('proc_nice')) {
            proc_nice($niceness);
        }

        $until = microtime(true) + max(1, (int) $this->option('seconds'));

        // A video still being made has its original's fingerprint already, and is about to be another file.
        $finished = $this->record($storage, MediaAsset::withTrashed()->where('status', MediaStatus::Ready), $until)
            && $this->record($storage, MediaVariant::query(), $until);

        $this->info("Recorded {$this->recorded} fingerprints; {$this->missing} files are not there, {$this->failed} could not be read.".($finished ? '' : ' Stopped at the time limit: run again for the rest.'));

        return self::SUCCESS;
    }

    /**
     * @param  Builder<MediaAsset>|Builder<MediaVariant>  $files
     * @return bool whether it got to the last of them
     */
    private function record(MediaStorage $storage, Builder $files, float $until): bool
    {
        return $files->whereNull('checksum_sha256')->select(['id', 'disk', 'path'])->chunkById(self::PAGE, function (Collection $page) use ($storage, $until): bool {
            foreach ($page as $file) {
                if (microtime(true) >= $until) {
                    return false;
                }

                try {
                    $this->recordOne($storage, $file);
                } catch (Throwable $exception) {
                    // Told of, and tried again by the next run: one unreadable file keeps no other from its fingerprint.
                    report($exception);
                    $this->failed++;
                }
            }

            return true;
        });
    }

    private function recordOne(MediaStorage $storage, MediaAsset|MediaVariant $file): void
    {
        $location = new MediaLocation($file->disk, $file->path);

        if (! $storage->exists($location)) {
            $this->missing++;

            return;
        }

        $stream = $storage->readStream($location);

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            $checksum = hash_final($hash);
        } finally {
            fclose($stream);
        }

        // Only while the row still names the file that was read and has no fingerprint: one stored over it meanwhile
        // brought its own. Straight to the table, so a fingerprint is no change to the asset itself.
        $this->recorded += $file->newQueryWithoutScopes()->toBase()
            ->where('id', $file->id)
            ->where('path', $file->path)
            ->whereNull('checksum_sha256')
            ->update(['checksum_sha256' => $checksum]);
    }
}
