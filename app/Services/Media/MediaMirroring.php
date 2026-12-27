<?php

namespace App\Services\Media;

use App\Enums\MediaStoreProvider;
use App\Models\MediaMirror;
use App\Services\Media\Exceptions\UnfitMediaFileException;
use App\Support\Settings\ProjectSettingsManager;
use Throwable;

/**
 * Keeps a whole copy of the site's media at every store beside the one the
 * site keeps it at (docs/architecture/media.md, "Copies"): what was stored
 * since the last time every few minutes, and once a day the whole of it. What
 * is hidden, erased or purged leaves the copies at once, with the site's own
 * (MediaRemover); the day's comparison takes away what did not.
 */
final readonly class MediaMirroring
{
    /** A row may be seen a moment after the time it carries: its transaction was still open. */
    private const int OVERLAP_MINUTES = 5;

    public function __construct(
        private MediaDisks $disks,
        private MediaStoreCopier $copier,
        private MediaStoreComparison $comparison,
        private ProjectSettingsManager $settings,
    ) {}

    /** @return list<MediaMirror> a row for each copy there is to be, and none for one there is no longer */
    public function mirrors(): array
    {
        $copies = $this->disks->copies();
        MediaMirror::query()->whereNotIn('provider', $copies)->delete();

        return array_map(fn (MediaStoreProvider $provider): MediaMirror => MediaMirror::query()->firstOrCreate(['provider' => $provider])->refresh(), $copies);
    }

    /** Brings to the copy what was stored since the last time, or the whole of it while it has never been compared. */
    public function follow(MediaMirror $mirror, float $seconds): void
    {
        $from = $this->settings->current()->mediaStore();

        if ($mirror->followed_until === null || $from === null) {
            $this->compare($mirror, $seconds);

            return;
        }

        $until = now()->subMinutes(self::OVERLAP_MINUTES);

        try {
            $outcome = $this->copier->bring(MediaFiles::changedSince($mirror->followed_until), $from, $mirror->provider, $seconds);

            if ($outcome->finished) {
                // What the last comparison of the whole found wrong stays said until the next one.
                $wasWhole = $mirror->checked_at !== null && $mirror->complete_at?->eq($mirror->checked_at) === true;
                $mirror->update(['followed_until' => $until, 'problem' => $wasWhole ? null : $mirror->problem]);
            } else {
                // So much changed that asking for each file takes the whole time: the next run goes on from a listing.
                $mirror->update(['followed_until' => null]);
            }
        } catch (Throwable $exception) {
            report($exception);
            $mirror->update(['problem' => $exception->getMessage()]);
        }
    }

    /**
     * Compares the whole copy with the site's rows, brings what it lacks and
     * takes away what the site has no more. Whole is a copy with every file a
     * store could be given: one the site itself has lost, or that is damaged
     * there, is media:audit's to tell of.
     */
    public function compare(MediaMirror $mirror, float $seconds): void
    {
        $from = $this->settings->current()->mediaStore();
        $began = now()->subMinutes(self::OVERLAP_MINUTES);
        $first = null;

        if ($from === null) {
            return;
        }

        try {
            $outcome = $this->copier->copy($from, $mirror->provider, $seconds, function (MediaLocation $file, ?Throwable $problem) use (&$first): void {
                $first ??= $problem === null || $problem instanceof UnfitMediaFileException ? null : "{$file->path}: {$problem->getMessage()}";
            });
            $isWhole = $outcome->finished && $outcome->failed === $outcome->unfit && $outcome->notRemoved === null;
            $checkedAt = now();
            // Files the store would not take this once: asked for again in minutes, not in a night.
            $isToGoOn = ! $outcome->finished || $outcome->failed > $outcome->unfit + $outcome->taken;
            // Of one cut short by its time how much is still to come takes another listing to say.
            $left = $outcome->finished ? null : $this->comparison->with($mirror->provider);

            $mirror->update([
                'checked_at' => $checkedAt,
                'files' => $left->files ?? $outcome->files,
                'missing' => $left === null ? $outcome->failed - $outcome->unfit : $left->missing + $left->different,
                'problem' => $isWhole ? null : ($first ?? $outcome->notRemoved),
                ...($isWhole ? ['complete_at' => $checkedAt] : []),
                // From here on what comes is followed; one cut short goes on in the next run, minutes later.
                'followed_until' => $isToGoOn ? null : $began,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            // Compared again in the next run, until the store answers.
            $mirror->update(['checked_at' => now(), 'problem' => $exception->getMessage(), 'followed_until' => null]);
        }
    }
}
