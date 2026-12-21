<?php

namespace App\Support\Translations;

use Closure;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * Reads and changes one line of a lang/ catalog file — `return [...]` of
 * nested arrays of strings — by its dotted path inside the file, touching
 * nothing else: the file is parsed, never run, and only the characters of the
 * one string (or the one item, added or taken away) are replaced, so its
 * layout, its comments and every other line stay exactly as written. A file
 * that would not parse afterwards is never written; with $save false nothing
 * is, the change only worked out, so a dry run fails where the real one would.
 *
 * Keys are matched as PHP reads them — `1 => …` is the line "1" — and the last
 * of two equal keys is the one changed, as it is the one PHP keeps. A string
 * written double-quoted stays double-quoted, its invisible characters (a
 * left-to-right mark, say) written as \u{…} escapes, as a new line holding
 * one is; anything else is written single-quoted. A line is a plain string;
 * anything else there is refused, as is a file that is not a catalog, and an
 * array spread (`...$other`) or a key PHP works out (`$group =>`) on the way
 * to the line, either of which may set it unseen. One change to a file runs
 * at a time, and never over the file changed since it was read.
 */
final class LangFileEditor
{
    /** Where a new line's text goes while the arrays around it are laid out. */
    private const string TEXT = "\0text\0";

    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    /** What the line reads, or null when the file or the line is not there. */
    public function read(string $path, string $line): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $item = $this->locate($this->catalog((string) file_get_contents($path), $path), explode('.', $line));

        if ($item === null) {
            return null;
        }

        if (! $item->value instanceof String_) {
            throw new RuntimeException("{$path}: {$line} is not a plain string.");
        }

        return $item->value->value;
    }

    /**
     * Makes the line read the text given, adding it — and the file — when it
     * is not there; with $while, only while it reads that ("" for not there),
     * checked in the very copy of the file that is changed.
     */
    public function write(string $path, string $line, string $text, bool $save = true, ?string $while = null): void
    {
        $this->exclusively($path, fn () => $this->writeLocked($path, $line, $text, $save, $while));
    }

    private function writeLocked(string $path, string $line, string $text, bool $save, ?string $while): void
    {
        $original = is_file($path) ? (string) file_get_contents($path) : null;
        $code = $original ?? "<?php\n\nreturn [\n];\n";
        $root = $this->catalog($code, $path);
        $keys = explode('.', $line);
        $item = $this->locate($root, $keys);

        if ($item !== null && ! $item->value instanceof String_) {
            throw new RuntimeException("{$path}: {$line} is not a plain string.");
        }

        self::stillReads($path, $line, $item, $while);

        if ($item !== null) {

            $double = $item->value->getAttribute('kind') === String_::KIND_DOUBLE_QUOTED;
            $code = $this->splice($code, $item->value->getStartFilePos(), $item->value->getEndFilePos(), self::literal($text, $double));
        } else {
            $code = $this->add($code, $root, $keys, $text, $path);
        }

        $this->save($path, $code, $save, $original);
    }

    /**
     * Takes the line out of the file, as if it had never been written — and
     * with it each group the line leaves empty; nothing when it is not there.
     * With $while, only while the line reads that, as write() checks it.
     */
    public function remove(string $path, string $line, bool $save = true, ?string $while = null): void
    {
        $this->exclusively($path, fn () => $this->removeLocked($path, $line, $save, $while));
    }

    /**
     * Runs one change to a catalog alone: another change to it through this
     * editor — another apply on the same checkout — waits from its reading of
     * the file to its writing. The check in save() stays for anything else.
     */
    private function exclusively(string $path, Closure $change): void
    {
        $directory = realpath(dirname($path)) ?: dirname($path);
        $lock = fopen(sys_get_temp_dir().'/rateguru-catalog-'.sha1($directory.'/'.basename($path)).'.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException("{$path} could not be locked to change it.");
        }

        try {
            $change();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function removeLocked(string $path, string $line, bool $save, ?string $while): void
    {
        if (! is_file($path)) {
            return;
        }

        $original = (string) file_get_contents($path);
        $code = $original;
        $keys = explode('.', $line);
        $found = $this->locate($this->catalog($code, $path), $keys);

        if ($found !== null && ! $found->value instanceof String_) {
            throw new RuntimeException("{$path}: {$line} is not a plain string.");
        }

        self::stillReads($path, $line, $found, $while);

        // Every definition the translator would read in turn goes — a key written twice, written whole with its
        // dots over the same path group by group, or one in a group written twice that pruning the later group
        // brings back — or the next would read once this one is gone.
        do {
            $nested = false;

            while (($item = $this->locate($this->catalog($code, $path), $keys)) !== null) {
                // A group where the line would be holds other lines: nothing is written rather than lose them.
                if (! $item->value instanceof String_) {
                    throw new RuntimeException("{$path}: {$line} is also a group of lines here. Nothing written.");
                }

                $whole = ($item->key instanceof String_ || $item->key instanceof Int_) && (string) $item->key->value === implode('.', $keys);
                $nested = $nested || count($keys) === 1 || ! $whole;
                $code = $this->cut($code, $item);
            }

            // The groups the line was in, each left with nothing, go too; the file's own array stays.
            for ($parents = array_slice($keys, 0, -1); $nested && $parents !== []; array_pop($parents)) {
                $parent = $this->find($this->catalog($code, $path), $parents);

                if (! $parent?->value instanceof Array_ || $parent->value->items !== []) {
                    break;
                }

                $code = $this->cut($code, $parent);
            }
        } while ($this->locate($this->catalog($code, $path), $keys) !== null);

        $this->save($path, $code, $save, $original);
    }

    /** Refuses a change made over what the caller compared: the line reads something else by now. */
    private static function stillReads(string $path, string $line, ?ArrayItem $item, ?string $while): void
    {
        $reads = $item?->value instanceof String_ ? $item->value->value : '';

        if ($while !== null && $reads !== $while) {
            throw new RuntimeException("{$path}: {$line} changed since it was read. Nothing written.");
        }
    }

    /** The item's whole line when it has one to itself, its comma included; else just the item and its comma. */
    private function cut(string $code, ArrayItem $item): string
    {
        $start = $item->getStartFilePos();
        $end = $item->getEndFilePos() + 1;
        $comma = self::commaAfter($code, $end);

        // A comment between the item and its comma stays where it is; the comma goes with the item.
        if ($comma !== null && trim(substr($code, $end, $comma - $end)) !== '') {
            $code = substr($code, 0, $comma).substr($code, $comma + 1);
            $comma = null;
        }

        $end = $comma === null ? $end : $comma + 1;
        $lineStart = strrpos(substr($code, 0, $start), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;

        if (trim(substr($code, $lineStart, $start - $lineStart)) === '' && preg_match('/\G[ \t]*\r?\n/', $code, $match, 0, $end) === 1) {
            [$start, $end] = [$lineStart, $end + strlen($match[0])];
        }

        return substr($code, 0, $start).substr($code, $end);
    }

    /** The catalog's returned array. */
    private function catalog(string $code, string $path): Array_
    {
        $statements = $this->parser->parse($code) ?? [];

        foreach ($statements as $statement) {
            if ($statement instanceof Return_ && $statement->expr instanceof Array_) {
                return $statement->expr;
            }
        }

        throw new RuntimeException("{$path} does not return an array of lines.");
    }

    /**
     * The item the translator reads for a line: a key written whole with its
     * dots ("nav.hot" => …) first, as Arr::get() looks, then the line group by
     * group (find()).
     *
     * @param  list<string>  $keys
     */
    private function locate(Array_ $root, array $keys): ?ArrayItem
    {
        if (count($keys) > 1 && ($whole = $this->find($root, [implode('.', $keys)])) !== null) {
            return $whole;
        }

        return $this->find($root, $keys);
    }

    /** Where the comma after $offset is — past spaces, line breaks and comments — or null when anything else comes first. */
    private static function commaAfter(string $code, int $offset): ?int
    {
        preg_match('~\G(?:\s+|/\*.*?\*/|(?://|#)[^\n]*)*~s', $code, $skipped, 0, $offset);
        $at = $offset + strlen($skipped[0] ?? '');

        return ($code[$at] ?? '') === ',' ? $at : null;
    }

    /**
     * The item at the path — the last of equal keys, as PHP keeps — matching
     * a key as PHP reads it, a number or a string.
     *
     * @param  list<string>  $keys
     */
    private function find(Array_ $array, array $keys): ?ArrayItem
    {
        $key = array_shift($keys);
        $found = null;

        foreach ($array->items as $item) {
            // Another array spread in may set the very key, after or over it: what PHP reads cannot be told here.
            if ($item->unpack) {
                throw new RuntimeException("An array spread into this catalog ({$key}) is not read or changed here: write its lines out.");
            }

            // So may a key PHP works out — a variable, a constant, an expression — or one left to count up.
            if (! $item->key instanceof String_ && ! $item->key instanceof Int_) {
                throw new RuntimeException("A key not written out as a string or a number in this catalog ({$key}) is not read or changed here: write it out.");
            }

            if ((string) $item->key->value === $key) {
                $found = $item;
            }
        }

        if ($found === null || $keys === []) {
            return $found;
        }

        return $found->value instanceof Array_ ? $this->find($found->value, $keys) : null;
    }

    /**
     * Adds a line inside the deepest array of its path the file has, the rest
     * of its path written as nested arrays, as the last item there — in the
     * file's own line endings.
     *
     * @param  list<string>  $keys
     */
    private function add(string $code, Array_ $array, array $keys, string $text, string $path): string
    {
        $depth = 1;

        while (count($keys) > 1) {
            $item = $this->find($array, [$keys[0]]);

            if ($item === null) {
                break;
            }

            if (! $item->value instanceof Array_) {
                throw new RuntimeException("{$path}: {$keys[0]} is a line, not a group of lines.");
            }

            $array = $item->value;
            array_shift($keys);
            $depth++;
        }

        $indent = $this->indentOf($code, $array, $depth);
        $eol = str_contains($code, "\r\n") ? "\r\n" : "\n";
        // The text goes in last, so a line break inside it is never indented or converted.
        $value = self::TEXT;

        foreach (array_reverse(array_slice($keys, 1)) as $key) {
            $value = "[\n{$indent}    ".self::key($key)." => {$value},\n{$indent}]";
        }

        $entry = str_replace("\n", $eol, $indent.self::key($keys[0]).' => '.$this->reindent($value, $indent).",\n");
        $entry = str_replace(self::TEXT, self::literal($text, false), $entry);

        // Before the closing bracket, on a line of its own; a last item without a comma gets one.
        $close = $array->getEndFilePos();
        $lastItem = end($array->items);

        if ($lastItem instanceof ArrayItem) {
            $after = $lastItem->getEndFilePos() + 1;
            $hasComma = self::commaAfter($code, $after) !== null;
            $code = $hasComma ? $code : $this->splice($code, $after, $after - 1, ',');
            $close += $hasComma ? 0 : 1;
        }

        $lineStart = strrpos(substr($code, 0, $close), "\n");
        $lineStart = $lineStart === false ? $close : $lineStart + 1;
        $closeIsAlone = trim(substr($code, $lineStart, $close - $lineStart)) === '';

        return $closeIsAlone
            ? substr($code, 0, $lineStart).$entry.substr($code, $lineStart)
            : substr($code, 0, $close).$eol.$entry.substr($code, $close);
    }

    /** The indentation of an array's items: its first item's, or four spaces a level. */
    private function indentOf(string $code, Array_ $array, int $depth): string
    {
        $first = $array->items[0] ?? null;

        if ($first instanceof ArrayItem) {
            $lineStart = strrpos(substr($code, 0, $first->getStartFilePos()), "\n");
            $lead = substr($code, $lineStart === false ? 0 : $lineStart + 1, $first->getStartFilePos() - ($lineStart === false ? 0 : $lineStart + 1));

            if (trim($lead) === '') {
                return $lead;
            }
        }

        return str_repeat('    ', $depth);
    }

    /** Nested arrays written at the item's indentation, each level four spaces deeper. */
    private function reindent(string $value, string $indent): string
    {
        $level = 0;
        $lines = explode("\n", $value);

        foreach ($lines as $index => $text) {
            if ($index === 0) {
                $level += substr_count($text, '[') - substr_count($text, ']');

                continue;
            }

            $trimmed = ltrim($text);
            $level -= str_starts_with($trimmed, ']') ? 1 : 0;
            $lines[$index] = $indent.str_repeat('    ', max(0, $level)).$trimmed;
            $level += str_ends_with($trimmed, '[') ? 1 : 0;
        }

        return implode("\n", $lines);
    }

    private function splice(string $code, int $start, int $end, string $with): string
    {
        return substr($code, 0, $start).$with.substr($code, $end + 1);
    }

    /** A key as PHP reads it back: a whole number unquoted, as the catalogs write one, anything else quoted. */
    private static function key(string $key): string
    {
        // Unquoted only while PHP reads it back as that very number: past the integer range it would be another key.
        return preg_match('/^(0|[1-9][0-9]*)$/', $key) === 1 && (string) (int) $key === $key ? $key : self::literal($key, false);
    }

    /**
     * A string as a PHP literal: double-quoted when it was, or when it holds a
     * character nobody would see in the file — each such character, and a
     * line break, then written as an escape — else single-quoted, where only a
     * backslash and a quote need escaping.
     */
    private static function literal(string $text, bool $double): string
    {
        if (! $double && preg_match('/[\p{Cc}\p{Cf}]/u', str_replace("\n", '', $text)) !== 1) {
            return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $text)."'";
        }

        $escaped = (string) preg_replace_callback('/[\\\\"$\p{Cc}\p{Cf}]/u', fn (array $match): string => match ($match[0]) {
            '\\' => '\\\\',
            '"' => '\\"',
            '$' => '\\$',
            "\n" => '\\n',
            "\t" => '\\t',
            "\r" => '\\r',
            default => sprintf('\\u{%04X}', mb_ord($match[0])),
        }, $text);

        return '"'.$escaped.'"';
    }

    /**
     * Writes the file — when it is to be — only when what is written parses
     * as a catalog, and only over the file as it was read ($original, null
     * for none): one changed meanwhile, by another apply or anything else, is
     * left as it is rather than lost under this change.
     */
    private function save(string $path, string $code, bool $save, ?string $original): void
    {
        $this->catalog($code, $path);

        if (! $save) {
            return;
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        // Written whole beside it, then put in its place in one step: a write cut short never leaves half a catalog.
        $temporary = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(4)).'.tmp';

        if (file_put_contents($temporary, $code) !== strlen($code)) {
            @unlink($temporary);

            throw new RuntimeException("{$path} could not be written.");
        }

        if (is_file($path)) {
            @chmod($temporary, fileperms($path) & 0o777);
        }

        clearstatcache(true, $path);

        if ((is_file($path) ? file_get_contents($path) : null) !== $original) {
            @unlink($temporary);

            throw new RuntimeException("{$path} changed while it was being edited. Nothing written: run it again.");
        }

        if (! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("{$path} could not be written.");
        }
    }
}
