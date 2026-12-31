<?php

namespace App\Services\Media;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\MediaVisibility;
use App\Models\MediaAsset;
use App\Services\Media\Exceptions\VideoIngestException;
use App\Support\Media\ImageOrientationClassifier;
use App\Support\Media\MediaAssetMetadata;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Turns a video or animated-GIF upload into what pages play, the way the
 * image ingest and variant generator do for a photo:
 *
 *   the original (private, as it arrived)
 *     -> probe, then the upload policy
 *     -> the master: H.264/AAC MP4, at most 1080 on the short side, public
 *     -> display renditions below it (video_720, video_480)
 *     -> a poster frame, put through the image variants (feed, detail, Open
 *        Graph) so everything that shows a still works for a video unchanged
 *     -> the asset Ready, with the master's picture, length and sound
 *
 * The asset arrives Processing, its disk and path naming the original. The
 * original's location is kept in metadata.original before anything else, so
 * a retry after a partial run reads the same original and rewrites the same
 * master path. A file the policy or ffmpeg refuses leaves the asset Failed
 * with a safe reason, and is not retried; anything else (a storage error, a
 * tool that timed out) is thrown for the queue to retry.
 */
final class VideoAssetProcessor
{
    private const string MASTER_MIME = 'video/mp4';

    /** Past ProcessVideoAssetJob's 900 s timeout, short of the media connection's 960 s retry window. */
    public const int LOCK_SECONDS = 930;

    public function __construct(
        private readonly VideoProbe $probe,
        private readonly VideoTranscoder $transcoder,
        private readonly MediaStorage $storage,
        private readonly MediaDisks $disks,
        private readonly MediaVariantWriter $writer,
        private readonly MediaRemover $remover,
        private readonly MediaVariantSpecificationRegistry $registry,
        private readonly ImageOrientationClassifier $orientation,
    ) {}

    /**
     * Whether the asset is now settled — false only when another run holds it
     * right now, so the caller tries again later rather than acknowledging a
     * job while the asset still waits.
     */
    public function process(MediaAsset $asset): bool
    {
        if ($asset->trashed() || $asset->status !== MediaStatus::Processing || $asset->media_type === MediaType::Image) {
            return true;
        }

        // One run per asset at a time: a retry racing the first attempt would
        // write the same files from two workers.
        $lock = self::lockFor($asset->id);

        if (! $lock->get()) {
            return false;
        }

        $work = sys_get_temp_dir().'/rateguru-video-'.Str::uuid()->toString();

        try {
            // Read again under the lock: a run that held it may have settled
            // the asset since this job loaded it. Inside the try, so a read
            // that fails still releases the lock.
            $asset->refresh();

            if ($asset->trashed() || $asset->status !== MediaStatus::Processing) {
                return true;
            }

            // Its wait is over: Media diagnostics counts it as being made from here.
            MediaAssetMetadata::change((int) $asset->id, fn (array $metadata): array => [...$metadata, 'processing_started_at' => now()->toIso8601ZuluString()]);
            $asset->refresh();

            self::clearStaleWorkDirectories();

            if (! @mkdir($work, 0o700)) {
                throw new RuntimeException('Could not create a work directory for video processing.');
            }

            $this->run($asset, $work);
        } catch (VideoIngestException $exception) {
            Log::warning('VideoAssetProcessor: video refused.', [
                'media_asset_id' => $asset->id,
                'exception_class' => $exception::class,
            ]);

            if ($exception->refusesTheFile()) {
                MediaAssetMetadata::change((int) $asset->id, fn (array $metadata): array => [...$metadata, 'refused_at' => now()->toIso8601ZuluString()]);
            }

            $asset->forceFill(['status' => MediaStatus::Failed, 'processing_error' => $exception->getMessage()])->save();
        } finally {
            exec('rm -rf '.escapeshellarg($work));
            $lock->release();
        }

        return true;
    }

    private function run(MediaAsset $asset, string $work): void
    {
        $original = $this->rememberOriginal($asset);
        $policy = VideoIngestPolicy::fromConfig();

        $source = $work.'/original';
        $this->storage->copyToFile($original, $source);
        $policy->assertWithinByteLimit((int) filesize($source));
        // One stored before its fingerprint was recorded: saved with the master, after which nothing tells it.
        $asset->source_sha256 ??= hash_file('sha256', $source) ?: null;

        $probe = $this->probe->probe($source);
        $policy->assertAcceptable($probe, (int) filesize($source));

        $animation = $asset->media_type === MediaType::Animation || $probe->formatName === 'gif';
        $withAudio = ! $animation && $probe->hasAudio();

        $master = $work.'/master.mp4';
        $this->transcoder->transcode($source, $probe, VideoRendition::master(), $master, $withAudio);
        $masterProbe = $this->probe->probe($master);

        $this->storeMaster($asset, $original, $master, $masterProbe, $animation, $withAudio);

        foreach (VideoRendition::displays() as $rendition) {
            if ($rendition->name === null || $rendition->shortSide >= min($masterProbe->width, $masterProbe->height)) {
                continue;
            }

            $output = "{$work}/{$rendition->name->value}.mp4";
            $this->transcoder->transcode($master, $masterProbe, $rendition, $output, $withAudio);
            $this->writer->writeFile($asset, $rendition->name, $this->produced($output, $this->probe->probe($output)));
        }

        $this->storePosterVariants($asset, $master, $masterProbe, $work);

        // When: media:sweep-videos deletes the original a retention period
        // after it. Through MediaAssetMetadata, not the copy loaded when the
        // run began: another writer may have added its own key since — the
        // sweeper's markers, an author notice's claim — which a save of that
        // copy would take back. Recorded before the asset reads as ready.
        MediaAssetMetadata::change((int) $asset->id, fn (array $metadata): array => [...$metadata, 'processed_at' => now()->toIso8601ZuluString()]);
        $asset->forceFill([
            'status' => MediaStatus::Ready,
            'processing_error' => null,
        ])->save();
    }

    /**
     * Where the original is: metadata.original once a run has started, the
     * asset's own disk and path before that — recorded at once, because the
     * asset's path moves to the master partway through.
     */
    private function rememberOriginal(MediaAsset $asset): MediaLocation
    {
        $metadata = $asset->metadata ?? [];
        $recorded = $metadata['original'] ?? null;

        if (is_array($recorded) && is_string($recorded['disk'] ?? null) && is_string($recorded['path'] ?? null)) {
            return new MediaLocation($recorded['disk'], $recorded['path']);
        }

        $asset->forceFill(['metadata' => [...$metadata, 'original' => ['disk' => $asset->disk, 'path' => $asset->path]]])->save();

        return new MediaLocation($asset->disk, $asset->path);
    }

    /**
     * The master replaces the original as the asset's file: public, under
     * post-videos, in a directory named after the original and named by its
     * own fingerprint — a retry whose master came out different is another
     * file, and the one before it goes — with the picture, length and sound
     * it actually has.
     */
    private function storeMaster(MediaAsset $asset, MediaLocation $original, string $master, VideoProbeResult $probe, bool $animation, bool $withAudio): void
    {
        $sha256 = hash_file('sha256', $master) ?: throw new RuntimeException('The video made could not be read.');
        $before = new MediaLocation($asset->disk, $asset->path);
        $location = new MediaLocation(
            $this->disks->public(),
            rtrim((string) config('media.directories.post_videos'), '/').'/'
                .($asset->created_at ?? now())->format('Y/m').'/'
                .pathinfo($original->path, PATHINFO_FILENAME).'/'.MediaAssetDirectory::masterName($sha256),
        );

        if ($this->disks->isOneFile($before, $location)) {
            // A retry that made the same master puts it where it is: unknown until all of it is there again.
            $asset->forceFill(['checksum_sha256' => null])->save();
        }

        $this->storage->putFile($location, $master, MediaVisibility::Public);

        $asset->forceFill([
            'disk' => $location->disk,
            'path' => $location->path,
            'visibility' => MediaVisibility::Public,
            'mime_type' => self::MASTER_MIME,
            'extension' => 'mp4',
            'byte_size' => (int) filesize($master),
            'checksum_sha256' => $sha256,
            'width' => $probe->width,
            'height' => $probe->height,
            'aspect_ratio' => round($probe->width / max(1, $probe->height), 6),
            'orientation' => $this->orientation->classify($probe->width, $probe->height),
            'duration_ms' => $probe->durationMs,
            'has_audio' => $withAudio && $probe->hasAudio(),
            'media_type' => $animation ? MediaType::Animation : MediaType::Video,
        ]);

        try {
            $asset->save();
        } catch (Throwable $exception) {
            $this->takeBack($asset, $location);

            throw $exception;
        }

        if (! $this->disks->isOneFile($before, $location) && ! $this->disks->isOneFile($before, $original)) {
            try {
                // From the copies too, unless they hold the new one by the same name.
                $before->path !== $location->path ? $this->remover->remove([$before]) : $this->storage->deleteIfExists($before);
            } catch (Throwable $exception) {
                // Named by nothing now, and still in the asset's directory: hiding, erasing or purging it deletes it.
                report($exception);
            }
        }
    }

    /**
     * Deletes a master its row was not given: a retry may make another, and
     * would not know of this one. The row is asked, since a save can fail
     * after it was stored.
     */
    private function takeBack(MediaAsset $asset, MediaLocation $master): void
    {
        try {
            if (! MediaAsset::withTrashed()->whereKey($asset->id)->whereIn('disk', $this->disks->namesOf($master->disk))->where('path', $master->path)->exists()) {
                $this->storage->deleteIfExists($master);
            }
        } catch (Throwable $exception) {
            // Still in the asset's directory: hiding, erasing or purging it deletes it.
            report($exception);
        }
    }

    /**
     * The poster goes through the same image variants a photo gets, so a
     * thumbnail, a share card or a game picker shows a video like a photo —
     * all but their AVIF copies: a <video poster> takes one address, never
     * a <picture>, and nothing else draws a video's still from a srcset that
     * could hold them, so they would only cost the run its CPU.
     */
    private function storePosterVariants(MediaAsset $asset, string $master, VideoProbeResult $masterProbe, string $work): void
    {
        $poster = $work.'/poster.png';
        $this->transcoder->poster($master, $masterProbe->durationMs, $poster);
        $bytes = (string) file_get_contents($poster);

        foreach ($this->registry->for(MediaKind::PostImage) as $specification) {
            if ($specification->alternativeOf !== null || $specification->wouldUpscale($masterProbe->width, $masterProbe->height)) {
                continue;
            }

            $this->writer->write($asset, $bytes, $specification, 'image/png');
        }
    }

    private function produced(string $path, VideoProbeResult $probe): ProducedMediaFile
    {
        return new ProducedMediaFile(
            localPath: $path,
            mimeType: self::MASTER_MIME,
            extension: 'mp4',
            byteSize: (int) filesize($path),
            width: $probe->width,
            height: $probe->height,
            durationMs: $probe->durationMs,
        );
    }

    /**
     * A run its job's timeout killed never reached its clean-up: any work
     * directory older than two hours — past every run's time — goes. Only a
     * run's own, named by its UUID: never another directory that shares the
     * prefix, such as the import's (rateguru-video-import-<uid>), whose
     * downloads clear themselves.
     */
    private static function clearStaleWorkDirectories(): void
    {
        foreach (glob(sys_get_temp_dir().'/rateguru-video-????????-????-????-????-????????????', GLOB_ONLYDIR) ?: [] as $stale) {
            if (filemtime($stale) < time() - 7200) {
                exec('rm -rf '.escapeshellarg($stale));
            }
        }
    }

    /**
     * The one lock a run holds on an asset — the database store, as
     * MediaVariantWriter's own lock: one mutex for every process on every
     * server. It expires a little after the job's timeout and before the
     * media connection's retry window, so a job redelivered after its worker
     * crashed always finds it free. VideoMediaSweeper asks for it too, to
     * leave alone an asset a run is working on.
     */
    /**
     * Whether a run is working on the asset right now: its lock is held. A
     * free lock is given back at once — this only asks.
     */
    public static function isRunningFor(int $assetId): bool
    {
        $lock = self::lockFor($assetId);

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }

    public static function lockFor(int $assetId): Lock
    {
        $store = Cache::store('database')->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The "database" cache store does not support locks.');
        }

        return $store->lock("media-video-process:{$assetId}", self::LOCK_SECONDS);
    }
}
