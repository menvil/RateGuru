<?php

use App\Support\Translations\LangFileEditor;
use Illuminate\Support\Arr;

/**
 * One line of a lang/ catalog file read and changed by its path in the file,
 * nothing else in the file touched: its layout, its quotes, its comments and
 * every other line stay as written.
 */
function langFileScratch(string $code): string
{
    $directory = catalogScratchDirectory();
    file_put_contents("{$directory}/ui.php", $code);

    return "{$directory}/ui.php";
}

afterEach(fn () => removeCatalogScratchDirectory($this));

const LANG_FILE_EXAMPLE = <<<'PHP'
<?php

// The site's interface.
return [
    'nav' => [
        'hot' => 'Hot',
        'new' => "New", // the newest first
    ],
    'votes' => '{1} :count vote|[2,*] :count votes',
];

PHP;

it('reads a line by its path, and nothing for a line or file that is not there', function () {
    $path = langFileScratch(LANG_FILE_EXAMPLE);
    $editor = new LangFileEditor;

    expect($editor->read($path, 'nav.hot'))->toBe('Hot')
        ->and($editor->read($path, 'nav.new'))->toBe('New')
        ->and($editor->read($path, 'votes'))->toBe('{1} :count vote|[2,*] :count votes')
        ->and($editor->read($path, 'nav.cold'))->toBeNull()
        ->and($editor->read($path, 'votes.one'))->toBeNull()
        ->and($editor->read(dirname($path).'/missing.php', 'nav.hot'))->toBeNull()
        ->and(fn () => $editor->read($path, 'nav'))->toThrow(RuntimeException::class, 'nav is not a plain string');
});

it('changes the one string, every other character of the file as it was', function () {
    $path = langFileScratch(LANG_FILE_EXAMPLE);
    $editor = new LangFileEditor;

    $editor->write($path, 'nav.new', "Fresh — it's here \\o/");
    $editor->write($path, 'votes', '{1} :count ballot|[2,*] :count ballots');

    expect(file_get_contents($path))->toBe(str_replace(
        ['"New"', "'{1} :count vote|[2,*] :count votes'"],
        // A double-quoted line stays double-quoted.
        ['"Fresh — it\'s here \\\\o/"', "'{1} :count ballot|[2,*] :count ballots'"],
        LANG_FILE_EXAMPLE,
    ))
        ->and($editor->read($path, 'nav.new'))->toBe("Fresh — it's here \\o/")
        ->and((require $path)['nav']['new'])->toBe("Fresh — it's here \\o/");
});

it('adds a line a file lacks as the last of its group, nested groups written out, at the file\'s indentation', function () {
    $path = langFileScratch(LANG_FILE_EXAMPLE);
    $editor = new LangFileEditor;

    $editor->write($path, 'nav.top', 'Top');
    $editor->write($path, 'feed.sort.newest', "Newest\nfirst");

    expect(require $path)->toBe([
        'nav' => ['hot' => 'Hot', 'new' => 'New', 'top' => 'Top'],
        'votes' => '{1} :count vote|[2,*] :count votes',
        'feed' => ['sort' => ['newest' => "Newest\nfirst"]],
    ])
        ->and(file_get_contents($path))->toContain("        'new' => \"New\", // the newest first\n        'top' => 'Top',\n    ],")
        ->and(file_get_contents($path))->toContain("    'feed' => [\n        'sort' => [\n            'newest' => 'Newest\nfirst',\n        ],\n    ],\n];");
});

it('starts a file a language lacks', function () {
    $path = dirname(langFileScratch(LANG_FILE_EXAMPLE)).'/fresh/mail.php';
    $editor = new LangFileEditor;

    $editor->write($path, 'verify.action', 'Потвърдете');

    expect(file_get_contents($path))->toBe("<?php\n\nreturn [\n    'verify' => [\n        'action' => 'Потвърдете',\n    ],\n];\n");
});

it('takes a line out, its line of the file with it', function () {
    $path = langFileScratch(LANG_FILE_EXAMPLE);
    $editor = new LangFileEditor;

    $editor->remove($path, 'nav.hot');
    $editor->remove($path, 'nav.cold');

    expect(file_get_contents($path))->toBe(str_replace("        'hot' => 'Hot',\n", '', LANG_FILE_EXAMPLE));
});

it('refuses a file that is not a catalog, and writes nothing that would not parse', function () {
    $path = langFileScratch("<?php\n\necho 'hi';\n");

    expect(fn () => (new LangFileEditor)->write($path, 'nav.hot', 'Hot'))->toThrow(RuntimeException::class, 'does not return an array of lines')
        ->and(file_get_contents($path))->toBe("<?php\n\necho 'hi';\n");
});

it('reads and writes a line whose key is a number, as PHP reads it, adding one unquoted', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'tier' => [\n        1 => 'Bronze',\n        2 => 'Silver',\n    ],\n];\n");
    $editor = new LangFileEditor;

    $editor->write($path, 'tier.1', 'Copper');
    $editor->write($path, 'tier.3', 'Gold');

    expect($editor->read($path, 'tier.1'))->toBe('Copper')
        ->and(require $path)->toBe(['tier' => [1 => 'Copper', 2 => 'Silver', 3 => 'Gold']])
        ->and(file_get_contents($path))->toContain("        1 => 'Copper',\n        2 => 'Silver',\n        3 => 'Gold',\n");
});

it('keeps a double-quoted line double-quoted, an invisible character in it written as its escape', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'filter' => \"Remove \\u{200E}:tag\",\n    'plain' => 'Plain',\n];\n");
    $editor = new LangFileEditor;

    $editor->write($path, 'filter', "Take away \u{200E}:tag \$1 \"now\"");
    $editor->write($path, 'plain', "Mark \u{200F} here");

    expect(file_get_contents($path))->toContain("'filter' => \"Take away \\u{200E}:tag \\\$1 \\\"now\\\"\",")
        ->and(file_get_contents($path))->toContain("'plain' => \"Mark \\u{200F} here\",")
        ->and(require $path)->toBe(['filter' => "Take away \u{200E}:tag \$1 \"now\"", 'plain' => "Mark \u{200F} here"]);
});

it('takes the groups a line leaves empty out with it, never the file\'s own array', function () {
    $path = langFileScratch(LANG_FILE_EXAMPLE);
    $editor = new LangFileEditor;

    $editor->write($path, 'feed.sort.newest', 'Newest');
    $editor->remove($path, 'feed.sort.newest');

    expect(file_get_contents($path))->toBe(LANG_FILE_EXAMPLE);

    $editor->remove($path, 'votes');
    $editor->remove($path, 'nav.hot');
    $editor->remove($path, 'nav.new');

    expect(require $path)->toBe([]);
});

it('works a change out without writing it, failing where writing would', function () {
    $path = langFileScratch(LANG_FILE_EXAMPLE);
    $editor = new LangFileEditor;

    $editor->write($path, 'nav.hot', 'Trending', false);

    expect(file_get_contents($path))->toBe(LANG_FILE_EXAMPLE)
        ->and(fn () => $editor->write($path, 'votes.one', 'x', false))->toThrow(RuntimeException::class, 'votes is a line, not a group of lines');
});

it('writes a line added to a file with Windows line endings in them', function () {
    $path = langFileScratch(str_replace("\n", "\r\n", LANG_FILE_EXAMPLE));

    (new LangFileEditor)->write($path, 'nav.top', 'Top');

    expect(file_get_contents($path))->toContain("        'top' => 'Top',\r\n    ],")
        ->and(substr_count(file_get_contents($path), "\n"))->toBe(substr_count(file_get_contents($path), "\r\n"));
});

it('takes out every definition of a line written twice, so none before it reads again', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav' => [\n        'hot' => 'older',\n        'hot' => 'Hot',\n        'new' => 'New',\n    ],\n];\n");

    (new LangFileEditor)->remove($path, 'nav.hot');

    expect(require $path)->toBe(['nav' => ['new' => 'New']]);
});

it('refuses a catalog that spreads another array in on the way to the line, which may set it unseen', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav' => ['hot' => 'Old'],\n    ...['nav' => ['hot' => 'Intervening']],\n];\n");

    expect(fn () => (new LangFileEditor)->read($path, 'nav.hot'))->toThrow(RuntimeException::class, 'An array spread')
        ->and(fn () => (new LangFileEditor)->write($path, 'nav.hot', 'New'))->toThrow(RuntimeException::class, 'An array spread');
});

it('changes a line only while it reads what was compared, in the copy it changes', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav' => [\n        'hot' => 'Hot',\n    ],\n];\n");
    $before = file_get_contents($path);

    expect(fn () => (new LangFileEditor)->write($path, 'nav.hot', 'New', true, 'Old'))->toThrow(RuntimeException::class, 'changed since it was read')
        ->and(fn () => (new LangFileEditor)->remove($path, 'nav.hot', true, 'Old'))->toThrow(RuntimeException::class, 'changed since it was read')
        ->and(file_get_contents($path))->toBe($before);

    (new LangFileEditor)->write($path, 'nav.hot', 'New', true, 'Hot');
    (new LangFileEditor)->write($path, 'nav.new', 'Fresh', true, '');

    expect(require $path)->toBe(['nav' => ['hot' => 'New', 'new' => 'Fresh']]);
});

it('refuses a catalog with a key PHP works out on the way to the line, which may set it unseen', function () {
    $path = langFileScratch("<?php\n\n\$group = 'nav';\n\nreturn [\n    'nav' => ['hot' => 'Old'],\n    \$group => ['hot' => 'Intervening'],\n];\n");

    expect(fn () => (new LangFileEditor)->read($path, 'nav.hot'))->toThrow(RuntimeException::class, 'A key not written out')
        ->and(fn () => (new LangFileEditor)->write($path, 'nav.hot', 'New'))->toThrow(RuntimeException::class, 'A key not written out');
});

it('writes a number past PHP\'s integers as a quoted key, so the line is the one asked for', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav' => [\n        'hot' => 'Hot',\n    ],\n];\n");

    (new LangFileEditor)->write($path, 'nav.9223372036854775808', 'Big');
    (new LangFileEditor)->write($path, 'nav.7', 'Seven');

    expect(require $path)->toBe(['nav' => ['hot' => 'Hot', '9223372036854775808' => 'Big', 7 => 'Seven']])
        ->and(file_get_contents($path))->toContain("'9223372036854775808' => 'Big'")->toContain('7 => \'Seven\'');
});

it('finds the comma after a comment, adding a line after one and taking one out before one', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'hot' => 'Hot' /* the menu's */,\n];\n");

    (new LangFileEditor)->write($path, 'new', 'New');

    expect(require $path)->toBe(['hot' => 'Hot', 'new' => 'New']);

    (new LangFileEditor)->remove($path, 'hot');

    expect(require $path)->toBe(['new' => 'New'])
        ->and(file_get_contents($path))->toContain("/* the menu's */");
});

it('reads, changes and takes out a line written whole with its dots, as the translator reads it', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav.hot' => 'Old',\n    'nav' => [\n        'hot' => 'Nested',\n        'new' => 'New',\n    ],\n];\n");

    expect((new LangFileEditor)->read($path, 'nav.hot'))->toBe(Arr::get(require $path, 'nav.hot'))->toBe('Old');

    (new LangFileEditor)->write($path, 'nav.hot', 'Changed', true, 'Old');

    expect(require $path)->toBe(['nav.hot' => 'Changed', 'nav' => ['hot' => 'Nested', 'new' => 'New']]);

    // Taken out, the line reads nothing: the definition under it goes too, and its group stays for the other line.
    (new LangFileEditor)->remove($path, 'nav.hot', true, 'Changed');

    expect(Arr::get(require $path, 'nav.hot'))->toBeNull()
        ->and(require $path)->toBe(['nav' => ['new' => 'New']]);
});

it('refuses to take out a line where a group of other lines sits under the same path, and writes nothing', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav.hot' => 'Old',\n    'nav' => [\n        'hot' => [\n            'child' => 'Child',\n        ],\n    ],\n];\n");
    $before = file_get_contents($path);

    expect(fn () => (new LangFileEditor)->remove($path, 'nav.hot', true, 'Old'))->toThrow(RuntimeException::class, 'also a group of lines')
        ->and(file_get_contents($path))->toBe($before);
});

it('takes out a line a group written twice would bring back, and keeps the group\'s other lines', function () {
    $path = langFileScratch("<?php\n\nreturn [\n    'nav' => [\n        'hot' => 'Older',\n        'cold' => 'Cold',\n    ],\n    'nav' => [\n        'hot' => 'New',\n    ],\n];\n");

    (new LangFileEditor)->remove($path, 'nav.hot', true, 'New');

    expect(Arr::get(require $path, 'nav.hot'))->toBeNull()
        ->and(require $path)->toBe(['nav' => ['cold' => 'Cold']]);
});
