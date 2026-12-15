<?php

namespace App\Support\Translations;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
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
 * that would not parse afterwards is never written.
 *
 * A line is a plain string; anything else there — a number, an expression,
 * a nested array where a line was expected — is refused, as is a file that is
 * not a catalog.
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

        $item = $this->find($this->catalog((string) file_get_contents($path), $path), explode('.', $line));

        if ($item === null) {
            return null;
        }

        if (! $item->value instanceof String_) {
            throw new RuntimeException("{$path}: {$line} is not a plain string.");
        }

        return $item->value->value;
    }

    /** Makes the line read the text given, adding it — and the file — when it is not there. */
    public function write(string $path, string $line, string $text): void
    {
        $code = is_file($path) ? (string) file_get_contents($path) : "<?php\n\nreturn [\n];\n";
        $root = $this->catalog($code, $path);
        $keys = explode('.', $line);
        $item = $this->find($root, $keys);

        if ($item !== null) {
            if (! $item->value instanceof String_) {
                throw new RuntimeException("{$path}: {$line} is not a plain string.");
            }

            $code = $this->splice($code, $item->value->getStartFilePos(), $item->value->getEndFilePos(), self::literal($text));
        } else {
            $code = $this->add($code, $root, $keys, $text);
        }

        $this->save($path, $code);
    }

    /** Takes the line out of the file, as if it had never been written; nothing when it is not there. */
    public function remove(string $path, string $line): void
    {
        if (! is_file($path)) {
            return;
        }

        $code = (string) file_get_contents($path);
        $item = $this->find($this->catalog($code, $path), explode('.', $line));

        if ($item === null) {
            return;
        }

        // The item's whole line when it has one to itself, its comma included; else just the item and its comma.
        $start = $item->getStartFilePos();
        $end = $item->getEndFilePos() + 1;
        $end += strspn($code, ' ', $end);
        $end += ($code[$end] ?? '') === ',' ? 1 : 0;
        $lineStart = strrpos(substr($code, 0, $start), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;

        if (trim(substr($code, $lineStart, $start - $lineStart)) === '' && preg_match('/\G[ \t]*\r?\n/', $code, $match, 0, $end) === 1) {
            [$start, $end] = [$lineStart, $end + strlen($match[0])];
        }

        $this->save($path, substr($code, 0, $start).substr($code, $end));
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

    /** @param  list<string>  $keys */
    private function find(Array_ $array, array $keys): ?ArrayItem
    {
        $key = array_shift($keys);

        foreach ($array->items as $item) {
            if ($item->key instanceof String_ && $item->key->value === $key) {
                if ($keys === []) {
                    return $item;
                }

                return $item->value instanceof Array_ ? $this->find($item->value, $keys) : null;
            }
        }

        return null;
    }

    /**
     * Adds a line inside the deepest array of its path the file has, the rest
     * of its path written as nested arrays, as the last item there.
     *
     * @param  list<string>  $keys
     */
    private function add(string $code, Array_ $array, array $keys, string $text): string
    {
        $depth = 1;

        while (count($keys) > 1) {
            $item = $this->find($array, [$keys[0]]);

            if ($item === null) {
                break;
            }

            if (! $item->value instanceof Array_) {
                throw new RuntimeException("{$keys[0]} is a line, not a group of lines.");
            }

            $array = $item->value;
            array_shift($keys);
            $depth++;
        }

        $indent = $this->indentOf($code, $array, $depth);
        // The text goes in last, so a line break inside it is never indented.
        $value = self::TEXT;

        foreach (array_reverse(array_slice($keys, 1)) as $key) {
            $value = "[\n{$indent}    ".self::literal($key)." => {$value},\n{$indent}]";
        }

        $value = str_replace(self::TEXT, self::literal($text), $this->reindent($value, $indent));
        $entry = $indent.self::literal($keys[0])." => {$value},\n";

        // Before the closing bracket, on a line of its own; a last item without a comma gets one.
        $close = $array->getEndFilePos();
        $lastItem = end($array->items);

        if ($lastItem instanceof ArrayItem) {
            $after = $lastItem->getEndFilePos() + 1;
            $hasComma = preg_match('/\G\s*,/', $code, $comma, 0, $after) === 1;
            $code = $hasComma ? $code : $this->splice($code, $after, $after - 1, ',');
            $close += $hasComma ? 0 : 1;
        }

        $lineStart = strrpos(substr($code, 0, $close), "\n");
        $lineStart = $lineStart === false ? $close : $lineStart + 1;
        $closeIsAlone = trim(substr($code, $lineStart, $close - $lineStart)) === '';

        return $closeIsAlone
            ? substr($code, 0, $lineStart).$entry.substr($code, $lineStart)
            : substr($code, 0, $close)."\n".$entry.substr($code, $close);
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

    /** A string as a single-quoted PHP literal: only a backslash and a quote need escaping there. */
    private static function literal(string $text): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $text)."'";
    }

    /** Writes the file only when what is written parses as a catalog. */
    private function save(string $path, string $code): void
    {
        $this->catalog($code, $path);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $code);
    }
}
