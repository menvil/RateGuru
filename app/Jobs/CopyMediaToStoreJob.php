<?php

namespace App\Jobs;

use App\Models\MediaStoreCopy;
use App\Services\Media\MediaFiles;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStoreCopier;
use App\Support\Media\MediaQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Copies the site's media from one store to another, a stretch at a time:
 * the media queue makes videos too, and an upload waits for no more than one
 * stretch. Each asks the store anew what it has, so one that was cut off is
 * simply gone on from.
 */
final class CopyMediaToStoreJob implements RunsOnMediaQueue, ShouldQueue
{
    use Queueable;

    private const int STRETCH_SECONDS = 120;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** The stretch, and the largest video begun at its very end. */
    public int $timeout = 600;

    public function __construct(public readonly int $copyId)
    {
        $this->onConnection(MediaQueue::connection());
    }

    public function handle(MediaStoreCopier $copier): void
    {
        $copy = MediaStoreCopy::query()->find($this->copyId);

        if ($copy === null || $copy->finished_at !== null) {
            return;
        }

        $copy->update(['worked_at' => now(), 'files' => $copy->files ?? MediaFiles::count()]);
        $outcome = $copier->copy($copy->source, $copy->target, microtime(true) + self::STRETCH_SECONDS, function (MediaLocation $file, ?Throwable $problem) use ($copy): void {
            $problem === null
                ? $copy->increment('copied', 1, ['worked_at' => now()])
                : $copy->update(['problem' => "{$file->path}: {$problem->getMessage()}", 'worked_at' => now()]);
        });

        // A file that would not go is not tried again by the next stretch of the same copying: it would never end.
        if ($outcome->finished || $outcome->failed > 0) {
            $copy->update(['failed' => $outcome->failed, 'finished_at' => now(), 'worked_at' => now()]);

            return;
        }

        self::dispatch($this->copyId);
    }

    public function failed(?Throwable $exception): void
    {
        MediaStoreCopy::query()->whereKey($this->copyId)->whereNull('finished_at')->update([
            'problem' => $exception?->getMessage() ?? 'The copying was cut off.',
            'finished_at' => now(),
        ]);
    }
}
