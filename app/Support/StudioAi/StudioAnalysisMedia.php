<?php

namespace App\Support\StudioAi;

use App\Enums\MediaType;
use App\Models\MediaAsset;

/**
 * What the post's request shows of a plan's media: one photo — a photo's
 * own, or a video's poster when its frames could not be taken — or frames of
 * a video or animated GIF, in order, with what the request says of the clip
 * (data(), framesLine()). Held in memory for the one request only, as its
 * images are.
 */
final readonly class StudioAnalysisMedia
{
    /**
     * @param  list<StudioAnalysisImage>  $images  one photo, or frames in the order they play
     * @param  array{kind: string, seconds: int|null, sound: bool}|null  $clip  what the clip is; none for a photo
     */
    private function __construct(
        public array $images,
        public ?array $clip,
    ) {}

    public static function photo(StudioAnalysisImage $image): self
    {
        return new self([$image], null);
    }

    /** @param  non-empty-list<StudioAnalysisImage>  $frames  in the order they play */
    public static function frames(MediaAsset $asset, array $frames): self
    {
        return new self($frames, self::clipOf($asset));
    }

    /**
     * What a video or animated GIF is, as a request's data says it: `video`
     * or `gif`, how many seconds it plays, and whether it has sound — a GIF
     * never has. None for a photo.
     *
     * @return array{kind: string, seconds: int|null, sound: bool}|null
     */
    public static function clipOf(MediaAsset $asset): ?array
    {
        return match ($asset->media_type) {
            MediaType::Video, MediaType::Animation => [
                'kind' => $asset->media_type === MediaType::Video ? 'video' : 'gif',
                'seconds' => $asset->duration_ms !== null ? max(1, (int) round($asset->duration_ms / 1000)) : null,
                'sound' => $asset->media_type === MediaType::Video && $asset->has_audio,
            ],
            default => null,
        };
    }

    /** Whether the images are frames of a video or GIF. */
    public function isClip(): bool
    {
        return $this->clip !== null;
    }

    /**
     * The clip in the request's data — `media: {kind, seconds, frames,
     * sound}` — or none for a photo.
     *
     * @return array{kind: string, seconds: int|null, frames: int, sound: bool}|null
     */
    public function data(): ?array
    {
        return $this->clip === null ? null : [
            'kind' => $this->clip['kind'],
            'seconds' => $this->clip['seconds'],
            'frames' => count($this->images),
            'sound' => $this->clip['sound'],
        ];
    }

    /**
     * The line the frames follow in the request, saying what they are; none
     * for a photo.
     */
    public function framesLine(): ?string
    {
        if ($this->clip === null) {
            return null;
        }

        $length = $this->clip['seconds'] !== null ? $this->clip['seconds'].'-second ' : '';
        $kind = $this->clip['kind'] === 'gif' ? 'animated GIF' : 'video';

        return sprintf('The next %d images are frames of one %s%s, in the order they play.', count($this->images), $length, $kind);
    }
}
