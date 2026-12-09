<?php

namespace App\Support\StudioAi;

use App\Enums\MediaType;
use App\Enums\MediaVariantName;
use App\Enums\StudioImageAnalysisError;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Support\Observability\DomainLogger;
use Throwable;

/**
 * Reads a plan's stored media to be analysed — only ever an asset the media
 * library holds, by its disk and path through MediaStorage: never an
 * arbitrary path, never a URL, and nothing downloaded.
 *
 * A photo (read()): the ~1280 px feed variant is read when it has one —
 * plenty for a description, and a fraction of the bytes — and the normalized
 * master otherwise; nothing is resized or re-encoded here. A video's or a
 * GIF's feed variant is its poster's. At most
 * content_studio.image_analysis.max_image_bytes are read, the bytes must be a
 * JPEG, PNG or WebP by their own signature, and the stream is closed however
 * the read ends.
 *
 * A video or animated GIF (media()) is shown by frames spread over its length
 * (StudioAnalysisFrameReader); when fewer than LEAST_FRAMES can be taken —
 * ffmpeg missing or failing, the master unreadable, the time up — its poster
 * is shown instead, as a photo is, and a warning logged. Nothing is written
 * anywhere that outlasts the read: the bytes live in memory for the one
 * request.
 */
final class StudioAnalysisImageReader
{
    /** The fewest frames that show a clip move; with fewer its poster is shown. */
    public const int LEAST_FRAMES = 2;

    public function __construct(
        private readonly MediaStorage $storage,
        private readonly StudioAnalysisFrameReader $frames,
        private readonly DomainLogger $logger,
    ) {}

    /**
     * What the post's request shows of the media: a photo, or a clip's
     * frames — its poster when they cannot be taken.
     *
     * @throws StudioImageAnalysisFailedException ImageMissing when there is no such media, ImageUnavailable when nothing of it can be read or sent
     */
    public function media(int $assetId): StudioAnalysisMedia
    {
        $asset = MediaAsset::query()->find($assetId) ?? throw new StudioImageAnalysisFailedException(StudioImageAnalysisError::ImageMissing);

        if ($asset->media_type === MediaType::Image) {
            return StudioAnalysisMedia::photo($this->still($asset));
        }

        $frames = [];
        $failure = null;

        try {
            $frames = $this->frames->read($asset);
        } catch (Throwable $exception) {
            $failure = $exception::class;
        }

        if (count($frames) >= self::LEAST_FRAMES) {
            return StudioAnalysisMedia::frames($asset, $frames);
        }

        $this->logger->warning('studio.image_analysis.frames_unavailable', [
            'media_asset_id' => $asset->id,
            'media_type' => $asset->media_type->value,
            'frames_taken' => count($frames),
            'exception_class' => $failure,
        ]);

        return StudioAnalysisMedia::photo($this->still($asset));
    }

    /**
     * The one picture of the media: a photo, or a video's poster.
     *
     * @throws StudioImageAnalysisFailedException ImageMissing when there is no such photo, ImageUnavailable when it cannot be read or sent
     */
    public function read(int $assetId): StudioAnalysisImage
    {
        $asset = MediaAsset::query()->find($assetId);

        if ($asset === null) {
            throw new StudioImageAnalysisFailedException(StudioImageAnalysisError::ImageMissing);
        }

        return $this->still($asset);
    }

    /**
     * @throws StudioImageAnalysisFailedException ImageUnavailable when it cannot be read or sent
     */
    private function still(MediaAsset $asset): StudioAnalysisImage
    {
        $variant = MediaVariant::query()
            ->where('media_asset_id', $asset->id)
            ->where('name', MediaVariantName::PostFeed1280)
            ->first();

        // The variant when it can be read; the master when it cannot, or
        // when there is none — a photo whose variants are still being made.
        if ($variant !== null) {
            $image = $this->attempt($variant->disk, $variant->path, $variant->width, $variant->height);

            if ($image !== null) {
                return $image;
            }
        }

        return $this->attempt($asset->disk, $asset->path, $asset->width, $asset->height)
            ?? throw new StudioImageAnalysisFailedException(StudioImageAnalysisError::ImageUnavailable);
    }

    private function attempt(string $disk, string $path, ?int $width, ?int $height): ?StudioAnalysisImage
    {
        $bytes = $this->bytesAt($disk, $path);

        return $bytes !== null ? StudioAnalysisImage::of($bytes, $width, $height) : null;
    }

    /** The file's bytes, or null when it is missing, unreadable or larger than may be sent. */
    private function bytesAt(string $disk, string $path): ?string
    {
        $limit = StudioAnalysisImage::maxBytes();

        try {
            // A location that is not one — a URL, say — is refused here too.
            $stream = $this->storage->readStream(new MediaLocation($disk, $path));
        } catch (Throwable) {
            return null;
        }

        try {
            // One byte past the limit tells a file at the limit from a larger one.
            $bytes = stream_get_contents($stream, $limit + 1);
        } catch (Throwable) {
            $bytes = false;
        } finally {
            fclose($stream);
        }

        return is_string($bytes) && strlen($bytes) <= $limit ? $bytes : null;
    }
}
