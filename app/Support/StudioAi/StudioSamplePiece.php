<?php

namespace App\Support\StudioAi;

/**
 * One part of a file given to the sample library: what one request to the
 * model carries. A piece of text — a run of a JSON list's items, or of a
 * file's lines — or a whole screenshot; or, for a piece too dense to read
 * whole, a half of it (`3.1`), or a half of that (`3.1.0`).
 *
 * Held in memory for the one request only — never stored, queued, cached or
 * logged — and never shown by a dump or a trace.
 */
final readonly class StudioSamplePiece
{
    /** A JSON list's items, written compactly. */
    public const ITEMS = 'items';

    /** Lines of text. */
    public const LINES = 'lines';

    /** A screenshot's bytes. */
    public const IMAGE = 'image';

    /**
     * @param  int  $index  the piece's place among the file's pieces, from 0
     * @param  int  $total  how many pieces the file was cut into
     * @param  string  $part  the piece (`3`), or the half of it it is (`3.1`, `3.1.0`)
     * @param  self::ITEMS|self::LINES|self::IMAGE  $shape
     */
    public function __construct(
        public string $sourceName,
        public string $mimeType,
        public int $index,
        public int $total,
        public string $content,
        public string $part = '0',
        public string $shape = self::LINES,
    ) {}

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /** Whether it is a half of a piece rather than a whole one. */
    public function isSection(): bool
    {
        return str_contains($this->part, '.');
    }

    /**
     * The same piece's half, with this content.
     *
     * @param  self::ITEMS|self::LINES  $shape
     */
    public function half(int $which, string $content, string $shape): self
    {
        return new self($this->sourceName, $this->mimeType, $this->index, $this->total, $content, $this->part.'.'.$which, $shape);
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
            'part' => $this->part,
            'shape' => $this->shape,
            'byteSize' => strlen($this->content),
        ];
    }
}
