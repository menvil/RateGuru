<?php

namespace App\Support\StudioAi;

use JsonException;

/**
 * Cuts a file given to the sample library into the pieces the model reads,
 * one request each, every piece at most `content_studio.sample_library.piece_bytes`
 * bytes — with no reading of the file's meaning: which site it came from,
 * what its columns are or where its comments sit is the model's to find.
 *
 * - A JSON list is cut between its items, each item kept whole — written
 *   compactly — unless one alone is larger than a piece, which is cut by the
 *   lines of its indented form.
 * - Any other JSON — an object, or anything that does not decode — and every
 *   other text is cut between its lines: an object written indented (one
 *   space a level, so its nesting shows at little cost), a page's HTML with
 *   its `<script>` and `<style>` blocks taken out and its whitespace
 *   collapsed, CSV, text and Markdown as they are. A line longer than a piece
 *   is cut where it breaks best — after a space, a `>` or a comma — and never
 *   inside a character.
 * - A screenshot is one piece, sent as an image.
 *
 * The same file and the same size always give the same pieces, so the job of
 * each piece cuts the stored file again and reads its own.
 */
final class StudioSamplePieces
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /** @return list<StudioSamplePiece> */
    public static function cut(StudioSampleFile $file, ?int $pieceBytes = null): array
    {
        $pieceBytes = max(1000, $pieceBytes ?? self::pieceBytes());

        if ($file->isImage()) {
            return [new StudioSamplePiece($file->name, $file->mimeType, 0, 1, $file->bytes)];
        }

        $text = $file->text();
        $chunks = match ($file->mimeType) {
            'application/json' => self::jsonChunks($text, $pieceBytes),
            'text/html' => self::lineChunks(self::withoutScriptsAndStyles($text), $pieceBytes),
            default => self::lineChunks($text, $pieceBytes),
        };
        $chunks = array_values(array_filter($chunks, fn (string $chunk): bool => trim($chunk) !== ''));
        $total = count($chunks);

        return array_map(
            fn (string $chunk, int $index): StudioSamplePiece => new StudioSamplePiece($file->name, $file->mimeType, $index, $total, $chunk),
            $chunks,
            array_keys($chunks),
        );
    }

    /** The size of a piece now, in bytes. */
    public static function pieceBytes(): int
    {
        $bytes = config('content_studio.sample_library.piece_bytes');

        return is_int($bytes) && $bytes >= 1000 ? $bytes : 120000;
    }

    /** A page's text without its scripts and styles, its whitespace collapsed and its empty lines gone. */
    public static function withoutScriptsAndStyles(string $html): string
    {
        foreach (['#<script\b[^>]*>.*?</script\s*>#is', '#<style\b[^>]*>.*?</style\s*>#is'] as $block) {
            $html = preg_replace($block, ' ', $html) ?? $html;
        }

        $lines = array_map(
            fn (string $line): string => trim((string) preg_replace('/[^\S\n]+/u', ' ', $line)),
            explode("\n", $html),
        );

        return implode("\n", array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    /** @return list<string> */
    private static function jsonChunks(string $text, int $max): array
    {
        try {
            // Objects stay objects, so `{}` is written back as it was.
            $decoded = json_decode($text, false, 4096, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return self::lineChunks($text, $max);
        }

        if (! is_array($decoded) || $decoded === []) {
            return self::lineChunks(self::indented($decoded), $max);
        }

        $chunks = [];
        $items = [];
        $size = 2;

        foreach ($decoded as $item) {
            $encoded = (string) json_encode($item, self::JSON_FLAGS);
            $oversized = strlen($encoded) + 2 > $max;

            if ($items !== [] && ($oversized || $size + 1 + strlen($encoded) > $max)) {
                $chunks[] = '['.implode(',', $items).']';
                $items = [];
                $size = 2;
            }

            if ($oversized) {
                array_push($chunks, ...self::lineChunks(self::indented($item), $max));

                continue;
            }

            $size += strlen($encoded) + ($items !== [] ? 1 : 0);
            $items[] = $encoded;
        }

        if ($items !== []) {
            $chunks[] = '['.implode(',', $items).']';
        }

        return $chunks;
    }

    /** JSON written one value a line, indented by one space a level. */
    private static function indented(mixed $value): string
    {
        $json = (string) json_encode($value, self::JSON_FLAGS | JSON_PRETTY_PRINT);

        return (string) preg_replace_callback('/^((?: {4})+)/m', fn (array $indent): string => str_repeat(' ', intdiv(strlen($indent[1]), 4)), $json);
    }

    /**
     * Runs of whole lines, each at most $max bytes.
     *
     * @return list<string>
     */
    private static function lineChunks(string $text, int $max): array
    {
        $chunks = [];
        $current = '';

        foreach (explode("\n", $text) as $line) {
            foreach (self::cutLine($line, $max) as $part) {
                if ($current === '') {
                    $current = $part;
                } elseif (strlen($current) + 1 + strlen($part) > $max) {
                    $chunks[] = $current;
                    $current = $part;
                } else {
                    $current .= "\n".$part;
                }
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * A line in parts of at most $max bytes, cut after the last space, `>` or
     * comma in a part's second half, or else where the part ends — never
     * inside a character.
     *
     * @return list<string>
     */
    private static function cutLine(string $line, int $max): array
    {
        $parts = [];

        while (strlen($line) > $max) {
            $part = mb_strcut($line, 0, $max, 'UTF-8');
            $break = max(strrpos($part, ' ') ?: 0, strrpos($part, '>') ?: 0, strrpos($part, ',') ?: 0);

            if ($break >= intdiv(strlen($part), 2)) {
                $part = substr($part, 0, $break + 1);
            }

            if ($part === '') {
                break;
            }

            $parts[] = $part;
            $line = substr($line, strlen($part));
        }

        $parts[] = $line;

        return $parts;
    }
}
