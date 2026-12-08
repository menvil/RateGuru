<?php

namespace App\Support\StudioAi;

/**
 * One piece of a file given to the sample library: what one request to the
 * model carries. A piece of text — a run of a JSON list's items, or of a
 * file's lines — or a whole screenshot. Held in memory for the one request
 * only — never stored, queued, cached or logged — and never shown by a dump
 * or a trace.
 */
final readonly class StudioSamplePiece
{
    public function __construct(
        public string $sourceName,
        public string $mimeType,
        public int $index,
        public int $total,
        public string $content,
    ) {}

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /** A screenshot's bytes as the data URL a request carries them in. */
    public function dataUrl(): string
    {
        return 'data:'.$this->mimeType.';base64,'.base64_encode($this->content);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'sourceName' => $this->sourceName,
            'mimeType' => $this->mimeType,
            'index' => $this->index,
            'total' => $this->total,
            'byteSize' => strlen($this->content),
        ];
    }
}
