<?php

namespace App\Support\StudioAi;

use finfo;

/**
 * A stored photo, or a frame of a video, read for one analysis request: its
 * bytes and what they are. Held in memory for the one request only — never
 * stored, queued, cached or logged — and never shown by a dump or a trace.
 */
final readonly class StudioAnalysisImage
{
    /** What OpenAI takes, told by the bytes' own signature. */
    private const SUPPORTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        public string $bytes,
        public string $mimeType,
        public ?int $width,
        public ?int $height,
    ) {}

    /**
     * The image these bytes are: a JPEG, PNG or WebP by their own signature,
     * no larger than may be sent (maxBytes()); none otherwise.
     */
    public static function of(string $bytes, ?int $width, ?int $height): ?self
    {
        if ($bytes === '' || strlen($bytes) > self::maxBytes()) {
            return null;
        }

        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return is_string($type) && in_array($type, self::SUPPORTED_TYPES, true)
            ? new self($bytes, $type, $width, $height)
            : null;
    }

    /** The most bytes one image of a request may have (content_studio.image_analysis.max_image_bytes). */
    public static function maxBytes(): int
    {
        $bytes = config('content_studio.image_analysis.max_image_bytes');

        return is_int($bytes) && $bytes > 0 ? $bytes : 8 * 1024 * 1024;
    }

    /** The bytes as the data URL a request carries them in. */
    public function dataUrl(): string
    {
        return 'data:'.$this->mimeType.';base64,'.base64_encode($this->bytes);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'mimeType' => $this->mimeType,
            'byteSize' => strlen($this->bytes),
            'width' => $this->width,
            'height' => $this->height,
        ];
    }
}
