<?php

namespace App\Support\StudioAi;

use App\Models\MediaAsset;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\Exceptions\MediaToolTimedOutException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Services\Media\Exceptions\VideoUnreadableException;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\VideoTranscoder;
use App\Support\Media\WorkerTemporaryDirectory;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Takes the frames of a stored video or animated GIF the post's request
 * shows (StudioAnalysisImageReader::media()): FEWEST_FRAMES to MOST_FRAMES
 * of them, more for a longer clip, spread evenly from SKIPPED_EDGE of the
 * way in to as far from the end — past a fade in, a title card, a fade out.
 *
 * Each is taken from the processed master by the one ffmpeg run that takes a
 * classifier's frames (VideoTranscoder::frame()), as a JPEG at most MAX_SIDE
 * on either side — the feed's own size — and kept only within the byte limit
 * of any image the request sends (StudioAnalysisImage::of()).
 *
 * The master is copied, and the frames written, into a directory of this run
 * alone inside the worker's own (WorkerTemporaryDirectory), removed however
 * the run ends; the frames are read into memory for the one request and
 * never stored as variants.
 *
 * It runs inside the post's job, whose request needs most of its time
 * (AnalyzeStudioPlanImageJob), so it has BUDGET_SECONDS in all, the copy
 * counted in: each ffmpeg run is bounded by what is left of them, and none
 * starts with less than a second left — a copy that took them all leaves no
 * frame, and the job gives its request what time is left. A frame ffmpeg
 * cannot take, or takes too long over, is left out; the frames taken are
 * returned, however few.
 */
final class StudioAnalysisFrameReader
{
    public const int FEWEST_FRAMES = 4;

    public const int MOST_FRAMES = 6;

    /** One frame for every this many seconds of the clip, between the fewest and the most. */
    public const int SECONDS_PER_FRAME = 5;

    /** The share of the clip at either end no frame is taken from. */
    public const float SKIPPED_EDGE = 0.05;

    /** The feed's own size, as a classifier's frames are taken. */
    public const int MAX_SIDE = 1280;

    /** How long the copy and every ffmpeg run may take in all. */
    public const int BUDGET_SECONDS = 5;

    /** A run its job's timeout killed left its files; cleared once past any job's time. */
    private const int STALE_AFTER_SECONDS = 600;

    public function __construct(
        private readonly MediaStorage $storage,
        private readonly VideoTranscoder $transcoder,
    ) {}

    /**
     * The frames taken, in the order they play; as few as the budget and
     * ffmpeg allowed, none included.
     *
     * @return list<StudioAnalysisImage>
     *
     * @throws MediaStorageException when the master cannot be copied
     * @throws MediaToolUnavailableException when ffmpeg is not on the host
     * @throws RuntimeException when the work directory cannot be made
     */
    public function read(MediaAsset $asset): array
    {
        if ($asset->duration_ms === null || $asset->duration_ms <= 0) {
            return [];
        }

        $deadline = now()->addSeconds(self::BUDGET_SECONDS);
        $directory = self::workDirectory();

        try {
            $video = $directory.'/master.mp4';
            $this->storage->copyToFile(new MediaLocation((string) $asset->disk, (string) $asset->path), $video);

            $frames = [];

            foreach (self::times($asset->duration_ms) as $index => $atMs) {
                // A whole second at least for a run, and never past the budget.
                $seconds = intdiv($deadline->getTimestampMs() - now()->getTimestampMs(), 1000);

                if ($seconds < 1) {
                    break;
                }

                $path = sprintf('%s/frame-%d.jpg', $directory, $index);

                try {
                    $this->transcoder->frame($video, $atMs / 1000, $path, self::MAX_SIDE, min($seconds, self::frameTimeout()));
                } catch (VideoUnreadableException|MediaToolTimedOutException) {
                    // Past the end of a container that claimed more, or a
                    // stalled seek: one frame short, and the rest still tell.
                    continue;
                }

                $frame = self::frameAt($path);

                if ($frame !== null) {
                    $frames[] = $frame;
                }
            }

            return $frames;
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /**
     * When the frames are taken, in milliseconds: as many as the clip's
     * length asks for, evenly from SKIPPED_EDGE of the way in to as far
     * from the end, both included.
     *
     * @return list<int>
     */
    public static function times(int $durationMs): array
    {
        $count = max(self::FEWEST_FRAMES, min(self::MOST_FRAMES, (int) ceil($durationMs / 1000 / self::SECONDS_PER_FRAME)));
        $from = $durationMs * self::SKIPPED_EDGE;
        $span = $durationMs * (1 - 2 * self::SKIPPED_EDGE);

        return array_map(fn (int $n): int => (int) round($from + $span * $n / ($count - 1)), range(0, $count - 1));
    }

    /** The frame ffmpeg wrote, while it is an image the request may send. */
    private static function frameAt(string $path): ?StudioAnalysisImage
    {
        if (! is_file($path) || filesize($path) > StudioAnalysisImage::maxBytes()) {
            return null;
        }

        $bytes = file_get_contents($path);
        $size = is_string($bytes) ? @getimagesizefromstring($bytes) : false;

        return is_string($bytes)
            ? StudioAnalysisImage::of($bytes, $size !== false ? $size[0] : null, $size !== false ? $size[1] : null)
            : null;
    }

    private static function frameTimeout(): int
    {
        return max(1, (int) config('media.video.frame_timeout_seconds'));
    }

    /**
     * This run's own directory inside the worker's: the frames are pictures
     * of an administrator's media, readable by this worker alone, and gone
     * when the run ends — or, if its job's timeout killed it first, when a
     * later run clears them.
     */
    private static function workDirectory(): string
    {
        $directory = WorkerTemporaryDirectory::prepare('studio-frames', self::STALE_AFTER_SECONDS).'/'.bin2hex(random_bytes(8));

        if (! mkdir($directory, 0o700)) {
            throw new RuntimeException('The frames work directory could not be made.');
        }

        return $directory;
    }
}
