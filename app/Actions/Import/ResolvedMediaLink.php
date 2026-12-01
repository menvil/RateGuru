<?php

namespace App\Actions\Import;

/**
 * What a link given to the upload form comes to: a picture to fetch now, or
 * a video to download once the post exists — never both — and the post's
 * source when the link was a post on a site. With it, what the form shows
 * before posting: a still of it, and a video's length when the site says.
 */
final readonly class ResolvedMediaLink
{
    public function __construct(
        public ?string $imageUrl,
        public ?string $videoUrl,
        public ?string $source,
        public ?string $previewImageUrl = null,
        public ?int $durationSeconds = null,
        // The page yt-dlp says the video is on, when that is another site's
        // (a YouTube video embedded in the page linked): held to the blocked
        // sites again on submit.
        public ?string $pageUrl = null,
    ) {}

    public function isVideo(): bool
    {
        return $this->videoUrl !== null;
    }

    /**
     * Whether the video is an animated GIF's file: a file the browser shows
     * as itself, so it is shown so before posting — as a GIF chosen from the
     * computer is — not said to be a video.
     */
    public function isGifFile(): bool
    {
        return $this->videoUrl !== null
            && str_ends_with(strtolower((string) parse_url($this->videoUrl, PHP_URL_PATH)), '.gif');
    }

    /**
     * Whether the video is a video file's own address — one a browser plays
     * as it is, before posting — rather than a page's, which only yt-dlp
     * reads.
     */
    public function isVideoFile(): bool
    {
        return $this->videoUrl !== null
            && in_array(strtolower(pathinfo((string) parse_url($this->videoUrl, PHP_URL_PATH), PATHINFO_EXTENSION)), ['mp4', 'm4v', 'mov', 'webm'], true);
    }

    /** What shows of it before posting: its picture, a video's still, or an animated GIF's file itself. */
    public function previewStill(): ?string
    {
        return $this->isGifFile() ? $this->videoUrl : $this->previewImageUrl;
    }

    /** @return array{imageUrl: ?string, videoUrl: ?string, source: ?string, previewImageUrl: ?string, durationSeconds: ?int, pageUrl: ?string} */
    public function toArray(): array
    {
        return [
            'imageUrl' => $this->imageUrl,
            'videoUrl' => $this->videoUrl,
            'source' => $this->source,
            'previewImageUrl' => $this->previewImageUrl,
            'durationSeconds' => $this->durationSeconds,
            'pageUrl' => $this->pageUrl,
        ];
    }

    /** @param  array<string, mixed>  $values */
    public static function fromArray(array $values): self
    {
        $string = fn (string $key): ?string => is_string($values[$key] ?? null) ? $values[$key] : null;

        return new self(
            $string('imageUrl'),
            $string('videoUrl'),
            $string('source'),
            $string('previewImageUrl'),
            is_int($values['durationSeconds'] ?? null) ? $values['durationSeconds'] : null,
            $string('pageUrl'),
        );
    }
}
