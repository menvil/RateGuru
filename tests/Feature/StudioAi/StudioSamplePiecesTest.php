<?php

use App\Enums\StudioSampleImportError;
use App\Support\StudioAi\StudioSampleFile;
use App\Support\StudioAi\StudioSamplePiece;
use App\Support\StudioAi\StudioSamplePieces;

/**
 * How a file given to the sample library is cut into the pieces the model
 * reads, with no reading of its meaning: a JSON list between its items,
 * anything else between its lines, a page without its scripts and styles,
 * and a screenshot whole — every piece within the size, and the same file
 * always cut the same way.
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
