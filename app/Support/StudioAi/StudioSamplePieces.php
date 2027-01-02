<?php

namespace App\Support\StudioAi;

use Generator;
use JsonException;

/**
 * Cuts a file given to the sample library into the parts the model reads, one
 * request each — with no reading of the file's meaning: which site it came
 * from, what its columns are or where its comments sit is the model's to find.
 *
 * What limits a request is what the model writes back — some 60 to 75 tokens
 * a sample — not what it reads, so a piece is sized by how much writing its
 * format holds for its bytes (budgetFor()):
 *
 * - A JSON file, mostly keys and metadata around a little writing, takes
 *   `content_studio.sample_library.piece_bytes` (120 KB). A JSON list is cut
 *   between its items, each item kept whole — written compactly — unless one
 *   alone is larger than a piece, which is cut by the lines of its indented
 *   form. Any other JSON — an object, or anything that does not decode — is
 *   cut by lines, an object written indented (one space a level, so its
 *   nesting shows at little cost — at most MOST_INDENT, so a deep file is
 *   never blown up many times over).
 * - Text, CSV, Markdown, pasted text and a page's HTML — with its `<script>`
 *   and `<style>` blocks taken out and its whitespace collapsed — are nearly
 *   all writing, and take `text_piece_bytes` (12 KB), cut between their lines.
 *   A line longer than a piece is cut where it breaks best — after a space, a
 *   `>` or a comma — and never inside a character.
 * - A screenshot is one piece, sent as an image.
 *
 * A piece the model still cannot read whole — its answer cut short, or too
 * slow — is read in halves (halves()), and a half in halves again, at most
 * MOST_SPLITS times: a part is named by its piece and the halves taken
 * (`3`, `3.1`, `3.1.0`). The same file and the same size always give the same
 * parts, so each job cuts the stored file again and reads its own.
 */
final class StudioSamplePieces
{
    /** How many times a piece may be halved: at most eight parts of one piece. */
    public const MOST_SPLITS = 3;

    /** The deepest indentation JSON is written with, in spaces. */
    public const MOST_INDENT = 32;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * The file's pieces, each at most $pieceBytes — the file's own budget
     * when none is given.
     *
     * @return list<StudioSamplePiece>
     *
     * @throws StudioSampleUnreadableException when its text cannot be cut
     */
    public static function cut(StudioSampleFile $file, ?int $pieceBytes = null): array
    {
        $pieceBytes = max(1000, $pieceBytes ?? self::budgetFor($file));

        if ($file->isImage()) {
            return [new StudioSamplePiece($file->name, $file->mimeType, 0, 1, $file->bytes, '0', StudioSamplePiece::IMAGE)];
        }

        $text = $file->text();
        $chunks = match ($file->mimeType) {
            'application/json' => self::jsonChunks($text, $pieceBytes),
            'text/html' => self::asLines(self::lineChunks(self::withoutScriptsAndStyles($text), $pieceBytes)),
            default => self::asLines(self::lineChunks($text, $pieceBytes)),
        };
        $chunks = array_values(array_filter($chunks, fn (array $chunk): bool => trim($chunk[0]) !== ''));
        $total = count($chunks);

        return array_map(
            fn (array $chunk, int $index): StudioSamplePiece => new StudioSamplePiece($file->name, $file->mimeType, $index, $total, $chunk[0], (string) $index, $chunk[1]),
            $chunks,
            array_keys($chunks),
        );
    }

    /**
     * One part of the file: a piece, or a half of one (`3.1`, `3.1.0`); null
     * for a part it has not.
     *
     * @throws StudioSampleUnreadableException when its text cannot be cut
     */
    public static function part(StudioSampleFile $file, string $part, int $pieceBytes): ?StudioSamplePiece
    {
        if (! self::isPart($part)) {
            return null;
        }

        $segments = explode('.', $part);
        $piece = self::cut($file, $pieceBytes)[(int) $segments[0]] ?? null;

        foreach (array_slice($segments, 1) as $which) {
            $piece = $piece !== null ? (self::halves($piece)[(int) $which] ?? null) : null;
        }

        return $piece;
    }

    /**
     * A piece in two, each about half its bytes: a run of JSON items between
     * its items, a single item by the lines of its indented form, lines
     * between its lines, and one long line where it breaks best. Null for a
     * screenshot, or a piece too small to halve.
     *
     * @return array{0: StudioSamplePiece, 1: StudioSamplePiece}|null
     */
    public static function halves(StudioSamplePiece $piece): ?array
    {
        if ($piece->isImage()) {
            return null;
        }

        $text = $piece->content;

        if ($piece->shape === StudioSamplePiece::ITEMS) {
            try {
                $items = json_decode($piece->content, false, 4096, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (JsonException) {
                $items = null;
            }

            if (is_array($items) && count($items) >= 2) {
                $encoded = array_map(fn (mixed $item): string => (string) json_encode($item, self::JSON_FLAGS), $items);
                $middle = intdiv(count($encoded), 2);

                return [
                    $piece->half(0, '['.implode(',', array_slice($encoded, 0, $middle)).']', StudioSamplePiece::ITEMS),
                    $piece->half(1, '['.implode(',', array_slice($encoded, $middle)).']', StudioSamplePiece::ITEMS),
                ];
            }

            if (is_array($items) && count($items) === 1) {
                $text = self::indented($items[0]);
            }
        }

        [$first, $second] = self::splitText($text);

        if (trim($first) === '' || trim($second) === '') {
            return null;
        }

        return [$piece->half(0, $first, StudioSamplePiece::LINES), $piece->half(1, $second, StudioSamplePiece::LINES)];
    }

    /** Whether this names a part: a piece's place, then at most MOST_SPLITS halves (`3.1.0`). */
    public static function isPart(string $part): bool
    {
        return preg_match('/\A(0|[1-9][0-9]{0,5})(\.[01]){0,'.self::MOST_SPLITS.'}\z/', $part) === 1;
    }

    /** How many times the part's piece was halved to make it. */
    public static function depth(string $part): int
    {
        return substr_count($part, '.');
    }

    /** The place of the piece the part belongs to. */
    public static function pieceOf(string $part): int
    {
        return (int) explode('.', $part)[0];
    }

    /**
     * The part read after this one, in the file's order: the second half after
     * the first, the next piece after a piece's last half; null after the last.
     */
    public static function nextPart(string $part, int $total): ?string
    {
        $segments = explode('.', $part);

        while (count($segments) > 1) {
            if (array_pop($segments) === '0') {
                $segments[] = '1';

                return implode('.', $segments);
            }
        }

        $next = (int) $segments[0] + 1;

        return $next < $total ? (string) $next : null;
    }

    /** What a piece of this file may hold, in bytes: much less for text, which is nearly all writing, than for JSON. */
    public static function budgetFor(StudioSampleFile $file): int
    {
        return self::budgetForType($file->mimeType);
    }

    /** What a piece of a file of this type may hold, in bytes. */
    public static function budgetForType(string $mimeType): int
    {
        return $mimeType === 'application/json'
            ? self::setting('piece_bytes', 120000)
            : self::setting('text_piece_bytes', 12000);
    }

    /**
     * A page's text without its scripts and styles, its whitespace collapsed
     * and its empty lines gone. The blocks are found by plain string search,
     * in one pass, so a script of any size is taken out whole; one never
     * closed takes the rest of the page with it, as a browser reads it.
     *
     * @throws StudioSampleUnreadableException when its whitespace cannot be collapsed
     */
    public static function withoutScriptsAndStyles(string $html): string
    {
        foreach (['script', 'style'] as $tag) {
            $html = self::withoutBlocks($html, $tag);
        }

        $lines = array_map(
            fn (string $line): string => trim(self::replaced('/[^\S\n]+/u', ' ', $line)),
            explode("\n", $html),
        );

        return implode("\n", array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    /** Every `<tag …>…</tag>` block of the page replaced by a space. */
    private static function withoutBlocks(string $html, string $tag): string
    {
        $lower = strtolower($html);
        $kept = '';
        $offset = 0;
        $length = strlen($html);

        while (($start = self::openingTag($lower, $tag, $offset)) !== null) {
            $kept .= substr($html, $offset, $start - $offset).' ';
            $closing = strpos($lower, '</'.$tag, $start);
            $end = $closing !== false ? strpos($lower, '>', $closing) : false;
            $offset = $end !== false ? $end + 1 : $length;
        }

        return $kept.substr($html, $offset);
    }

    /** Where the next `<tag` opening that tag — not `<tagname` — starts, from $offset. */
    private static function openingTag(string $lower, string $tag, int $offset): ?int
    {
        $needle = '<'.$tag;

        while (($at = strpos($lower, $needle, $offset)) !== false) {
            $after = $lower[$at + strlen($needle)] ?? '>';

            if ($after === '>' || $after === '/' || ctype_space($after)) {
                return $at;
            }

            $offset = $at + 1;
        }

        return null;
    }

    /**
     * @return list<array{0: string, 1: StudioSamplePiece::ITEMS|StudioSamplePiece::LINES}>
     */
    private static function jsonChunks(string $text, int $max): array
    {
        try {
            // Objects stay objects, so `{}` is written back as it was.
            $decoded = json_decode($text, false, 4096, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return self::asLines(self::lineChunks($text, $max));
        }

        if (! is_array($decoded) || $decoded === []) {
            return self::asLines(self::lineChunks(self::indented($decoded), $max));
        }

        return iterator_to_array(self::itemChunks($decoded, $max), false);
    }

    /**
     * A JSON list's items, as many to a chunk as fit; an item too large for
     * one alone written as lines.
     *
     * @param  array<mixed>  $decoded
     * @return Generator<int, array{0: string, 1: StudioSamplePiece::ITEMS|StudioSamplePiece::LINES}>
     */
    private static function itemChunks(array $decoded, int $max): Generator
    {
        $items = [];
        $size = 2;

        foreach ($decoded as $item) {
            $encoded = (string) json_encode($item, self::JSON_FLAGS);
            $oversized = strlen($encoded) + 2 > $max;

            if ($items !== [] && ($oversized || $size + 1 + strlen($encoded) > $max)) {
                yield ['['.implode(',', $items).']', StudioSamplePiece::ITEMS];
                $items = [];
                $size = 2;
            }

            if ($oversized) {
                yield from self::asLines(self::lineChunks(self::indented($item), $max));

                continue;
            }

            $size += strlen($encoded) + ($items !== [] ? 1 : 0);
            $items[] = $encoded;
        }

        if ($items !== []) {
            yield ['['.implode(',', $items).']', StudioSamplePiece::ITEMS];
        }
    }

    /**
     * @param  list<string>  $chunks
     * @return list<array{0: string, 1: StudioSamplePiece::LINES}>
     */
    private static function asLines(array $chunks): array
    {
        return array_map(fn (string $chunk): array => [$chunk, StudioSamplePiece::LINES], $chunks);
    }

    /**
     * JSON written one value a line, indented by one space a level — never
     * more than MOST_INDENT — written from its compact form in one pass, so
     * however deep the JSON nests, what is written stays within a few times
     * the file's size, where PHP's own pretty print spends four spaces a
     * level on every line.
     */
    private static function indented(mixed $value): string
    {
        $json = (string) json_encode($value, self::JSON_FLAGS);
        $length = strlen($json);
        $written = [];
        $depth = 0;
        $at = 0;
        $pad = fn (int $depth): string => "\n".str_repeat(' ', min($depth, self::MOST_INDENT));

        while ($at < $length) {
            // A run of anything but structure goes as it is.
            $run = strcspn($json, '"{}[],:', $at);

            if ($run > 0) {
                $written[] = substr($json, $at, $run);
                $at += $run;

                continue;
            }

            $char = $json[$at];

            if ($char === '"') {
                $end = $at + 1;

                // To the closing quote, past every escaped character.
                while ($end < $length && ($end += strcspn($json, '"\\', $end)) < $length && $json[$end] === '\\') {
                    $end += 2;
                }

                $written[] = substr($json, $at, $end - $at + 1);
                $at = $end + 1;

                continue;
            }

            $next = $json[$at + 1] ?? '';
            $written[] = match (true) {
                ($char === '{' && $next === '}') || ($char === '[' && $next === ']') => $char.$next,
                $char === '{', $char === '[' => $char.$pad(++$depth),
                $char === '}', $char === ']' => $pad(--$depth).$char,
                $char === ',' => ','.$pad($depth),
                default => ': ',
            };
            $at += (($char === '{' && $next === '}') || ($char === '[' && $next === ']')) ? 2 : 1;
        }

        return implode('', $written);
    }

    /**
     * Text in two at the line boundary nearest its middle, or — one line —
     * where that line breaks best near its middle.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitText(string $text): array
    {
        $lines = explode("\n", $text);

        if (count($lines) >= 2) {
            $half = strlen($text) / 2;
            $bytes = 0;
            $cut = 1;

            foreach ($lines as $index => $line) {
                $bytes += strlen($line) + 1;

                if ($bytes >= $half) {
                    $cut = max(1, min(count($lines) - 1, $index + 1));

                    break;
                }
            }

            return [implode("\n", array_slice($lines, 0, $cut)), implode("\n", array_slice($lines, $cut))];
        }

        if (strlen($text) < 200) {
            return [$text, ''];
        }

        $parts = self::cutLine($text, (int) ceil(strlen($text) / 2));

        return [$parts[0], implode('', array_slice($parts, 1))];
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

    /** @throws StudioSampleUnreadableException when the expression gives up on the text */
    private static function replaced(string $pattern, string $replacement, string $subject): string
    {
        $replaced = preg_replace($pattern, $replacement, $subject);

        if ($replaced === null) {
            throw new StudioSampleUnreadableException('The text could not be read: '.preg_last_error_msg().'.');
        }

        return $replaced;
    }

    private static function setting(string $key, int $default): int
    {
        $bytes = config("content_studio.sample_library.{$key}");

        return is_int($bytes) && $bytes >= 1000 ? $bytes : $default;
    }
}
