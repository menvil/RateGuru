<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleImportError;
use App\Models\StudioSampleImport;
use Illuminate\Http\UploadedFile;

/**
 * A file given to the sample library, held in memory: its name, its format
 * and its bytes. Whatever it holds — any site's JSON, a page's HTML, a CSV
 * with any columns, text, Markdown or a screenshot — is the model's to read;
 * the format only says how it is cut into pieces (StudioSamplePieces).
 *
 * The format is told by the file's extension, and a screenshot's by its own
 * bytes too: a file that claims to be an image and is not one is refused.
 * Text is read as UTF-8 — Windows-1252 when it is not valid UTF-8 — without
 * a byte-order mark.
 */
final readonly class StudioSampleFile
{
    /** Each format, by the type an import keeps it as, and the extensions that name it. */
    public const FORMATS = [
        'application/json' => ['json'],
        'text/html' => ['html', 'htm'],
        'text/csv' => ['csv'],
        'text/plain' => ['txt'],
        'text/markdown' => ['md', 'markdown'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
    ];

    private function __construct(
        public string $name,
        public string $mimeType,
        public string $bytes,
    ) {}

    /**
     * An uploaded file, read whole, or why it is not taken: an unknown
     * extension, a screenshot that is no image, an empty file or one larger
     * than the library takes.
     */
    public static function fromUpload(UploadedFile $upload): self|StudioSampleImportError
    {
        $size = $upload->getSize();

        if (is_int($size) && $size > self::maxBytes()) {
            return StudioSampleImportError::FileTooLarge;
        }

        $path = $upload->getRealPath();
        $bytes = $path !== false ? @file_get_contents($path) : false;

        if ($bytes === false) {
            return StudioSampleImportError::FileMissing;
        }

        return self::named((string) $upload->getClientOriginalName(), $bytes);
    }

    /**
     * What is wrong with a file by its name and size alone, before it is
     * read: an extension the library does not read, nothing in it, or more
     * than it takes. Null when nothing is, yet.
     */
    public static function precheck(string $name, int $size): ?StudioSampleImportError
    {
        $extension = strtolower(pathinfo(self::cleanName($name), PATHINFO_EXTENSION));

        return match (true) {
            ! in_array($extension, array_merge(...array_values(self::FORMATS)), true) => StudioSampleImportError::UnsupportedFile,
            $size <= 0 => StudioSampleImportError::EmptyFile,
            $size > self::maxBytes() => StudioSampleImportError::FileTooLarge,
            default => null,
        };
    }

    /** The extensions the library reads, as a file input's `accept` lists them. */
    public static function accept(): string
    {
        return implode(',', array_map(fn (string $extension): string => '.'.$extension, array_merge(...array_values(self::FORMATS))));
    }

    /** Text pasted in the drawer, read as a plain text file. */
    public static function pasted(string $text): self|StudioSampleImportError
    {
        return self::checked(StudioSampleImport::PASTED_TEXT, 'text/plain', $text);
    }

    /** A file by its name and bytes; its format told by the extension. */
    public static function named(string $name, string $bytes): self|StudioSampleImportError
    {
        $name = self::cleanName($name);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mimeType = null;

        foreach (self::FORMATS as $type => $extensions) {
            if (in_array($extension, $extensions, true)) {
                $mimeType = $type;
            }
        }

        if ($mimeType === null) {
            return StudioSampleImportError::UnsupportedFile;
        }

        return self::checked($name, $mimeType, $bytes);
    }

    /** A file an import stored, as the import keeps it: its name and type. */
    public static function stored(StudioSampleImport $import, string $bytes): self|StudioSampleImportError
    {
        return array_key_exists($import->source_mime, self::FORMATS)
            ? self::checked($import->source_name, $import->source_mime, $bytes)
            : StudioSampleImportError::UnsupportedFile;
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /** The extension it is stored with on the private disk. */
    public function extension(): string
    {
        return self::FORMATS[$this->mimeType][0];
    }

    /**
     * The bytes as text: UTF-8, without a byte-order mark and without NUL —
     * UTF-16 by its byte-order mark, Windows-1252 when it is not valid UTF-8.
     * Empty for a screenshot.
     */
    public function text(): string
    {
        if ($this->isImage()) {
            return '';
        }

        $text = match (true) {
            str_starts_with($this->bytes, "\xFF\xFE") => (string) mb_convert_encoding(substr($this->bytes, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($this->bytes, "\xFE\xFF") => (string) mb_convert_encoding(substr($this->bytes, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($this->bytes, "\xEF\xBB\xBF") => substr($this->bytes, 3),
            default => $this->bytes,
        };

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        return str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);
    }

    /** The largest file the library takes, in bytes. */
    public static function maxBytes(): int
    {
        $bytes = config('content_studio.sample_library.max_file_bytes');

        return is_int($bytes) && $bytes > 0 ? $bytes : 4 * 1024 * 1024;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'mimeType' => $this->mimeType, 'byteSize' => strlen($this->bytes)];
    }

    private static function checked(string $name, string $mimeType, string $bytes): self|StudioSampleImportError
    {
        if (strlen($bytes) > self::maxBytes()) {
            return StudioSampleImportError::FileTooLarge;
        }

        if (trim($bytes) === '') {
            return StudioSampleImportError::EmptyFile;
        }

        if (str_starts_with($mimeType, 'image/')) {
            $image = @getimagesizefromstring($bytes);

            if ($image === false || $image['mime'] !== $mimeType) {
                return StudioSampleImportError::UnsupportedFile;
            }
        }

        return new self($name, $mimeType, $bytes);
    }

    /** The name as it is shown and kept: one line, without a path, at most 255 characters. */
    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', basename(str_replace('\\', '/', $name))));

        return mb_substr($name !== '' ? $name : 'Untitled file', 0, 255);
    }
}
