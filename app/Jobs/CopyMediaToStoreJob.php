<?php

namespace App\Jobs;

use App\Models\MediaStoreCopy;
use App\Services\Media\MediaFiles;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStoreCopier;
use App\Support\Media\MediaQueue;
use App\Support\Settings\ProjectSettingsManager;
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

    /**
     * To the store the site has just moved to, it looks once more so long
     * after: a job that began before the move may have stored a file at the
     * one before, and none runs for longer (ProcessVideoAssetJob).
     */
    public const int LOOKS_AGAIN_AFTER_MINUTES = 20;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** The stretch, and the largest video begun at its very end. */
    public int $timeout = 600;

    public function __construct(public readonly int $copyId, public readonly bool $isLastLook = false)
    {
        $this->onConnection(MediaQueue::connection());
    }

    public function handle(MediaStoreCopier $copier, ProjectSettingsManager $settings): void
    {
        $copy = MediaStoreCopy::query()->find($this->copyId);

        if ($copy === null || $copy->finished_at !== null) {
            return;
        }

        $copy->update(['worked_at' => now(), 'files' => $copy->files ?? MediaFiles::count()]);
        $outcome = $copier->copy($copy->source, $copy->target, self::STRETCH_SECONDS, function (MediaLocation $file, ?Throwable $problem) use ($copy): void {
            $problem === null
                ? $copy->increment('copied', 1, ['worked_at' => now()])
                : $copy->update(['problem' => "{$file->path}: {$problem->getMessage()}", 'worked_at' => now()]);
        });

        // Each stretch passes by the files that would not go, so it ends: with the last file, or with one that got nowhere.
        if (! $outcome->finished && $outcome->copied > 0) {
            self::dispatch($this->copyId, $this->isLastLook);

            return;
        }

        // To the store the site keeps its media at, whatever became of the first look: nothing else brings what is there.
        if (! $this->isLastLook && $settings->current()->mediaStore() === $copy->target) {
            self::dispatch($this->copyId, true)->delay(now()->addMinutes(self::LOOKS_AGAIN_AFTER_MINUTES));

            return;
        }

        $copy->update(['failed' => $outcome->failed, 'finished_at' => now(), 'worked_at' => now(), ...($outcome->notRemoved !== null || $outcome->failed === 0 ? ['problem' => $outcome->notRemoved] : [])]);
    }

    public function failed(?Throwable $exception): void
    {
        $copy = MediaStoreCopy::query()->whereKey($this->copyId)->whereNull('finished_at')->first();

        if ($copy === null) {
            return;
        }

        $problem = $exception?->getMessage() ?? 'The copying was cut off.';

        if (! $this->isLastLook && app(ProjectSettingsManager::class)->current()->mediaStore() === $copy->target) {
            // What came to the store before is still to be looked for once, all the more.
            $copy->update(['problem' => $problem, 'worked_at' => now()]);
            self::dispatch($this->copyId, true)->delay(now()->addMinutes(self::LOOKS_AGAIN_AFTER_MINUTES));

            return;
        }

        $copy->update(['problem' => $problem, 'finished_at' => now()]);
    }
}
