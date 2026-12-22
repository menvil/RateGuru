<?php

namespace App\Console\Commands;

use App\Enums\MediaStatus;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLifecycleService;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use RuntimeException;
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

    /** This many files in a row that cannot be read is a disk that does not answer, not that many bad files. */
    private const int FAILURES_IN_A_ROW = 10;

    protected $signature = 'media:record-checksums
        {--seconds=600 : No file is started after this many seconds; the next run goes on}
        {--niceness=10 : How much lower than the site\'s this run\'s CPU priority is (0 keeps it)}';

    protected $description = 'Record the fingerprints of stored files that have none.';

    private int $recorded = 0;

    private int $missing = 0;

    private int $failed = 0;

    private int $failedInARow = 0;

    private ?Throwable $firstFailure = null;

    /**
     * When the scheduler starts it: after the night's backups and Sunday's
     * restore tests, staging twenty minutes before production, so the two
     * targets sharing one host never read their whole media at once.
     */
    public static function at(string $environment): string
    {
        return $environment === 'staging' ? '06:20' : '06:40';
    }

    public function handle(MediaStorage $storage): int
    {
        // One instance serves every call of a process.
        [$this->recorded, $this->missing, $this->failed, $this->failedInARow, $this->firstFailure] = [0, 0, 0, 0, null];
        $niceness = max(0, min(19, (int) $this->option('niceness')));

        if ($niceness > 0 && function_exists('proc_nice')) {
            proc_nice($niceness);
        }

        $until = microtime(true) + max(0, (int) $this->option('seconds'));

        // A video still being made has its original's fingerprint already, and is about to be another file.
        $finished = $this->record($storage, MediaAsset::withTrashed()->where('status', MediaStatus::Ready)->select('id as asset_id'), $until)
            && $this->record($storage, MediaVariant::query()->select('media_asset_id as asset_id'), $until);

        if ($this->firstFailure !== null) {
            // Once a run, with its count below: a disk that is gone would report every file on it.
            report($this->firstFailure);
        }

        $this->info("Recorded {$this->recorded} fingerprints; {$this->missing} files are not there, {$this->failed} could not be read.".match (true) {
            $finished => '',
            $this->failedInARow >= self::FAILURES_IN_A_ROW => ' Stopped: '.self::FAILURES_IN_A_ROW.' files in a row could not be read.',
            default => ' Stopped at the time limit: run again for the rest.',
        });

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  Builder<MediaAsset>|Builder<MediaVariant>  $files
     * @return bool whether it got to the last of them
     */
    private function record(MediaStorage $storage, Builder $files, float $until): bool
    {
        return $files->whereNull('checksum_sha256')->addSelect(['id', 'disk', 'path'])->chunkById(self::PAGE, function (Collection $page) use ($storage, $until): bool {
            foreach ($page as $file) {
                if (microtime(true) >= $until) {
                    return false;
                }

                try {
                    // Under the lock its files are written, moved and deleted under, so that the file read is the one
                    // the row is left with. One held now is read by the next run.
                    MediaLifecycleService::assetFilesLock((int) $file->getAttribute('asset_id'))->get(fn () => $this->recordOne($storage, $file));
                    $this->failedInARow = 0;
                } catch (Throwable $exception) {
                    // Tried again by the next run: one unreadable file keeps no other from its fingerprint.
                    $this->firstFailure ??= $exception;
                    $this->failed++;

                    if (++$this->failedInARow >= self::FAILURES_IN_A_ROW) {
                        return false;
                    }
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
            $read = hash_update_stream($hash, $stream);
            $checksum = hash_final($hash);
        } finally {
            fclose($stream);
        }

        // A read that breaks off ends the stream like its end does: the fingerprint of a part would stand for good.
        if ($read !== ($size = $storage->size($location))) {
            throw new RuntimeException("Read {$read} of {$size} bytes of [{$location->disk}:{$location->path}].");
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
