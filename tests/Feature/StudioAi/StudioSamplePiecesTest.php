<?php

use App\Enums\StudioSampleImportError;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\StudioAi\StudioSamplePiece;
use App\Support\StudioAi\StudioSamplePieces;

/**
 * How a file given to the sample library is cut into the pieces the model
 * reads, with no reading of its meaning: a JSON list between its items,
 * anything else between its lines, a page without its scripts and styles,
 * and a screenshot whole — every piece within its format's size, the same
 * file always cut the same way — and how a piece too dense to read whole is
 * halved, and its parts named and followed.
 */
function sampleFile(string $name, string $bytes): StudioSampleFile
{
    $file = StudioSampleFile::named($name, $bytes);

    expect($file)->toBeInstanceOf(StudioSampleFile::class);

    return $file;
}

/** @return list<string> */
function pieceContents(StudioSampleFile $file, int $bytes): array
{
    return array_map(fn (StudioSamplePiece $piece): string => $piece->content, StudioSamplePieces::cut($file, $bytes));
}

it('cuts a JSON list between its items, each item whole, every piece within the size', function () {
    $items = array_map(fn (int $i): array => ['id' => $i, 'body' => str_repeat('word ', 40).$i, 'author' => "user{$i}"], range(1, 60));
    $file = sampleFile('comments.json', json_encode($items, JSON_PRETTY_PRINT));

    $pieces = StudioSamplePieces::cut($file, 2000);
    $read = [];

    foreach ($pieces as $index => $piece) {
        expect(strlen($piece->content))->toBeLessThanOrEqual(2000)
            ->and($piece->index)->toBe($index)
            ->and($piece->total)->toBe(count($pieces))
            ->and($piece->mimeType)->toBe('application/json');

        $read = [...$read, ...json_decode($piece->content, true, 512, JSON_THROW_ON_ERROR)];
    }

    expect(count($pieces))->toBeGreaterThan(1)
        ->and($read)->toBe($items);
});

it('keeps the whole of a small JSON list in one piece, written compactly', function () {
    $file = sampleFile('posts.json', "[\n  {\"title\": \"Sunny day\", \"empty\": {}},\n  {\"title\": \"Ünïcode 😍\"}\n]");

    expect(pieceContents($file, 120000))->toBe(['[{"title":"Sunny day","empty":{}},{"title":"Ünïcode 😍"}]']);
});

it('cuts a JSON item larger than a piece by the lines of its indented form', function () {
    $thread = [['kind' => 'Listing', 'data' => ['children' => array_map(fn (int $i): array => ['body' => str_repeat('x', 300).$i], range(1, 20))]]];
    $pieces = pieceContents(sampleFile('thread.json', json_encode($thread)), 1500);

    expect(count($pieces))->toBeGreaterThan(1)
        ->and($pieces[0])->toStartWith("{\n \"kind\": \"Listing\",\n \"data\": {\n  \"children\": [");

    foreach ($pieces as $piece) {
        expect(strlen($piece))->toBeLessThanOrEqual(1500);
    }
});

it('cuts a JSON object, and JSON that does not decode, by lines', function () {
    $object = pieceContents(sampleFile('export.json', '{"post":{"title":"Hi","comments":["a","b"]}}'), 120000);
    $broken = pieceContents(sampleFile('broken.json', "{\"a\": 1,\nnot json"), 120000);

    expect($object)->toBe(["{\n \"post\": {\n  \"title\": \"Hi\",\n  \"comments\": [\n   \"a\",\n   \"b\"\n  ]\n }\n}"])
        ->and($broken)->toBe(["{\"a\": 1,\nnot json"]);
});

it('cuts text, CSV and Markdown between their lines', function (string $name) {
    $lines = array_map(fn (int $i): string => "line {$i} ".str_repeat('a', 90), range(1, 50));
    $pieces = pieceContents(sampleFile($name, implode("\r\n", $lines)), 1000);

    expect(count($pieces))->toBeGreaterThan(1)
        ->and(explode("\n", implode("\n", $pieces)))->toBe($lines);

    foreach ($pieces as $piece) {
        expect(strlen($piece))->toBeLessThanOrEqual(1000);
    }
})->with(['notes.txt', 'export.csv', 'thread.md']);

it('cuts a line longer than a piece where it breaks best, never inside a character', function () {
    $line = str_repeat('😍 hello, ', 400);
    $pieces = pieceContents(sampleFile('one-line.txt', $line), 1000);

    expect(implode('', $pieces))->toBe($line)
        ->and(count($pieces))->toBeGreaterThan(1);

    foreach ($pieces as $piece) {
        expect(strlen($piece))->toBeLessThanOrEqual(1000)
            ->and(mb_check_encoding($piece, 'UTF-8'))->toBeTrue();
    }
});

it('takes a page’s scripts and styles out and collapses its whitespace', function () {
    $html = "<html>\n<head><style>body { color: red }</style>\n<SCRIPT type=\"text/javascript\">var secret = 'x';\n</SCRIPT></head>\n<body>\n\n   <p>Nice    smile</p>\t\t<p>Agreed</p>\n<script>track()</script>\n</body></html>";

    expect(pieceContents(sampleFile('thread.html', $html), 120000))
        ->toBe(["<html>\n<head>\n</head>\n<body>\n<p>Nice smile</p> <p>Agreed</p>\n</body></html>"]);
});

it('sends a screenshot whole, as one image piece', function () {
    $bytes = jpegMarkerBytes(20, 10);
    $pieces = StudioSamplePieces::cut(sampleFile('thread.JPG', $bytes), 1000);

    expect($pieces)->toHaveCount(1)
        ->and($pieces[0]->isImage())->toBeTrue()
        ->and($pieces[0]->mimeType)->toBe('image/jpeg')
        ->and($pieces[0]->content)->toBe($bytes);
});

it('reads text that is not UTF-8 as Windows-1252, without a byte-order mark', function () {
    expect(pieceContents(sampleFile('old.txt', "\xEF\xBB\xBFcaf\xC3\xA9"), 120000))->toBe(['café'])
        ->and(pieceContents(sampleFile('older.txt', "caf\xE9 \x93ok\x94"), 120000))->toBe(['café “ok”']);
});

it('cuts the same file the same way every time', function () {
    $file = sampleFile('comments.json', json_encode(array_map(fn (int $i): array => ['body' => str_repeat('b', 200).$i], range(1, 30))));

    expect(pieceContents($file, 1500))->toBe(pieceContents($file, 1500));
});

it('refuses a file by its kind, its size or its emptiness, and a screenshot that is no image', function (string $name, string $bytes, StudioSampleImportError $error) {
    config(['content_studio.sample_library.max_file_bytes' => 1000]);

    expect(StudioSampleFile::named($name, $bytes))->toBe($error);
})->with([
    'an unknown kind' => ['archive.zip', 'PK…', StudioSampleImportError::UnsupportedFile],
    'no extension' => ['README', 'text', StudioSampleImportError::UnsupportedFile],
    'too large' => ['big.txt', str_repeat('a', 1001), StudioSampleImportError::FileTooLarge],
    'empty' => ['empty.txt', '', StudioSampleImportError::EmptyFile],
    'only whitespace' => ['blank.csv', "  \n\t", StudioSampleImportError::EmptyFile],
    'a screenshot that is text' => ['shot.png', 'not an image', StudioSampleImportError::UnsupportedFile],
    'a JPEG named PNG' => ['shot.png', fn (): string => jpegMarkerBytes(), StudioSampleImportError::UnsupportedFile],
]);

it('tells a file’s kind and size apart before it is read', function () {
    config(['content_studio.sample_library.max_file_bytes' => 1000]);

    expect(StudioSampleFile::precheck('c.json', 10))->toBeNull()
        ->and(StudioSampleFile::precheck('c.exe', 10))->toBe(StudioSampleImportError::UnsupportedFile)
        ->and(StudioSampleFile::precheck('c.json', 0))->toBe(StudioSampleImportError::EmptyFile)
        ->and(StudioSampleFile::precheck('c.json', 1001))->toBe(StudioSampleImportError::FileTooLarge)
        ->and(StudioSampleFile::accept())->toBe('.json,.html,.htm,.csv,.txt,.md,.markdown,.jpg,.jpeg,.png,.webp');
});

it('keeps a file’s name on one line, without its path', function () {
    expect(sampleFile("C:\\exports\\re\nddit.json", '[1]')->name)->toBe('re ddit.json')
        ->and(StudioSampleFile::pasted('hello')->name)->toBe('Pasted text');
});

it('sizes a piece by how much writing its format holds: far less text than JSON', function () {
    config(['content_studio.sample_library.piece_bytes' => 120000, 'content_studio.sample_library.text_piece_bytes' => 12000]);
    $lines = implode("\n", array_map(fn (int $i): string => "lol same {$i}", range(1, 3000)));

    expect(StudioSamplePieces::budgetFor(sampleFile('a.json', '[1]')))->toBe(120000)
        ->and(StudioSamplePieces::budgetFor(sampleFile('a.csv', 'a')))->toBe(12000)
        ->and(StudioSamplePieces::budgetFor(sampleFile('a.html', 'a')))->toBe(12000)
        ->and(StudioSamplePieces::budgetFor(StudioSampleFile::pasted('a')))->toBe(12000)
        ->and(count(StudioSamplePieces::cut(sampleFile('comments.txt', $lines))))->toBe((int) ceil(strlen($lines) / 12000))
        ->and(count(StudioSamplePieces::cut(sampleFile('comments.json', json_encode(explode("\n", $lines))))))->toBe(1);
});

it('halves a run of JSON items between its items, and a single item by the lines of its indented form', function () {
    $items = new StudioSamplePiece('c.json', 'application/json', 0, 1, '[{"a":1},{"b":2},{"c":3}]', '0', StudioSamplePiece::ITEMS);
    $single = new StudioSamplePiece('c.json', 'application/json', 0, 1, '[{"body":"'.str_repeat('w', 150).'","replies":["one","two"]}]', '2', StudioSamplePiece::ITEMS);

    [$first, $second] = StudioSamplePieces::halves($items);
    [$top, $bottom] = StudioSamplePieces::halves($single);

    expect([$first->content, $first->part, $first->shape])->toBe(['[{"a":1}]', '0.0', StudioSamplePiece::ITEMS])
        ->and([$second->content, $second->part])->toBe(['[{"b":2},{"c":3}]', '0.1'])
        ->and($top->part)->toBe('2.0')
        ->and($top->shape)->toBe(StudioSamplePiece::LINES)
        ->and($top->content."\n".$bottom->content)->toBe("{\n \"body\": \"".str_repeat('w', 150)."\",\n \"replies\": [\n  \"one\",\n  \"two\"\n ]\n}");
});

it('halves lines at the line nearest the middle, one long line where it breaks best, and never a screenshot or a scrap', function () {
    $lines = new StudioSamplePiece('t.txt', 'text/plain', 0, 1, "aaaa\nbbbb\ncccc\ndddd");
    $long = new StudioSamplePiece('t.txt', 'text/plain', 0, 1, str_repeat('word ', 100));

    [$first, $second] = StudioSamplePieces::halves($lines);
    [$start, $end] = StudioSamplePieces::halves($long);

    expect([$first->content, $second->content])->toBe(["aaaa\nbbbb", "cccc\ndddd"])
        ->and($start->content.$end->content)->toBe(str_repeat('word ', 100))
        ->and(strlen($start->content))->toBeLessThanOrEqual(250)
        ->and($start->content)->toEndWith(' ')
        ->and(StudioSamplePieces::halves(new StudioSamplePiece('t.txt', 'text/plain', 0, 1, 'too short to halve')))->toBeNull()
        ->and(StudioSamplePieces::halves(new StudioSamplePiece('s.png', 'image/png', 0, 1, 'bytes', '0', StudioSamplePiece::IMAGE)))->toBeNull();
});

it('finds a part by its piece and the halves taken, and none it has not', function () {
    $file = sampleFile('notes.txt', implode("\n", array_map(fn (int $i): string => "line {$i} ".str_repeat('z', 40), range(1, 60))));
    $pieces = StudioSamplePieces::cut($file, 1000);

    expect(StudioSamplePieces::part($file, '1', 1000)?->content)->toBe($pieces[1]->content)
        ->and(StudioSamplePieces::part($file, '1.1', 1000)?->content)->toBe(StudioSamplePieces::halves($pieces[1])[1]->content)
        ->and(StudioSamplePieces::part($file, '1.1.0', 1000)?->part)->toBe('1.1.0')
        ->and(StudioSamplePieces::part($file, '99', 1000))->toBeNull();

    foreach (['', 'a', '01', '1.2', '1.', '1.0.0.0.0', '-1'] as $part) {
        expect(StudioSamplePieces::isPart($part))->toBeFalse("{$part} names no part")
            ->and(StudioSamplePieces::part($file, $part, 1000))->toBeNull();
    }
});

it('names the part read after each one, in the file’s order', function (string $part, int $total, ?string $next) {
    expect(StudioSamplePieces::nextPart($part, $total))->toBe($next);
})->with([
    'the next piece' => ['0', 3, '1'],
    'after the last piece' => ['2', 3, null],
    'the second half' => ['1.0', 3, '1.1'],
    'after a second half' => ['1.1', 3, '2'],
    'after the last piece’s second half' => ['2.1', 3, null],
    'a quarter' => ['0.1.0', 3, '0.1.1'],
    'after the last eighth' => ['0.1.1.1', 3, '1'],
    'after a first quarter’s second eighth' => ['0.0.0.1', 3, '0.0.1'],
]);

it('takes a script of any size out of a page whole, in one pass', function () {
    $html = '<p>before</p><script>'.str_repeat("var x = '<p>not text</p>';\n", 60000).'</script><p>after</p>';

    expect(strlen($html))->toBeGreaterThan(1_000_000)
        ->and(StudioSamplePieces::withoutScriptsAndStyles($html))->toBe('<p>before</p> <p>after</p>');
});

it('takes out only script and style blocks, and drops the rest of a page after one never closed', function () {
    expect(StudioSamplePieces::withoutScriptsAndStyles('<scripts-list>kept</scripts-list><styled>kept too</styled><STYLE media="x">gone</Style >!'))
        ->toBe('<scripts-list>kept</scripts-list><styled>kept too</styled> !')
        ->and(StudioSamplePieces::withoutScriptsAndStyles("<p>kept</p>\n<script>never closed\n<p>gone</p>"))->toBe('<p>kept</p>');
});

it('reads UTF-16 by its byte-order mark, and drops NUL from any text', function () {
    $text = "Nice smile 😍\nagreed";

    expect(sampleFile('le.txt', "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'))->text())->toBe($text)
        ->and(sampleFile('be.csv', "\xFE\xFF".mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))->text())->toBe($text)
        ->and(sampleFile('nul.txt', "a\0b")->text())->toBe('ab');
});

it('writes JSON indented in one pass, strings untouched, however its structure characters fall inside them', function () {
    $value = ['say' => 'a "quoted" {brace}, [bracket]: \\ back', 'empty' => [], 'none' => new stdClass, 'list' => [1, 2.5, true, null]];
    $pieces = pieceContents(sampleFile('odd.json', json_encode(['top' => $value])), 120000);

    expect($pieces)->toBe([implode("\n", [
        '{',
        ' "top": {',
        '  "say": "a \"quoted\" {brace}, [bracket]: \\\\ back",',
        '  "empty": [],',
        '  "none": {},',
        '  "list": [',
        '   1,',
        '   2.5,',
        '   true,',
        '   null',
        '  ]',
        ' }',
        '}',
    ])])
        ->and(json_decode($pieces[0], true))->toBe(['top' => ['say' => 'a "quoted" {brace}, [bracket]: \\ back', 'empty' => [], 'none' => [], 'list' => [1, 2.5, true, null]]]);
});

it('never indents deeper than its cap, so a deeply nested file stays within a few times its size', function () {
    $value = ['leaf' => array_map(fn (int $i): string => "s{$i}", range(1, 2000))];

    for ($level = 0; $level < 200; $level++) {
        $value = ['n' => $value];
    }

    $json = json_encode($value, depth: 1024);
    $written = implode("\n", pieceContents(sampleFile('deep.json', $json), 4_000_000));

    expect(strlen($written))->toBeLessThan(strlen($json) * 20)
        ->and(max(array_map(fn (string $line): int => strlen($line) - strlen(ltrim($line, ' ')), explode("\n", $written))))->toBe(StudioSamplePieces::MOST_INDENT);
});
