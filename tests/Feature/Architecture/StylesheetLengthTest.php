<?php

/*
 * A stylesheet holds one subject — the sign-in sheet, a game's round, a
 * static page's text, an admin screen — so it can be read whole and a change
 * to one subject touches one file. A file that has grown past
 * STYLESHEET_LINE_LIMIT lines holds several and is split by subject, keeping
 * the rules in the order they apply. Every stylesheet under resources/css is
 * held to it, the administration's included.
 */

const STYLESHEET_LINE_LIMIT = 1000;

/** The lines of a stylesheet's source, its last one counted whether or not a newline ends it. */
function stylesheetLineCount(string $source): int
{
    return substr_count($source, "\n") + ($source !== '' && ! str_ends_with($source, "\n") ? 1 : 0);
}

/** @return array<string, int> every stylesheet under resources/css, by its path under resources/, with its number of lines */
function stylesheetLengths(): array
{
    $lengths = [];

    foreach (stylesheets() as $path) {
        $lengths[$path] = stylesheetLineCount((string) file_get_contents(resource_path($path)));
    }

    return $lengths;
}

it('keeps every stylesheet to one subject, short enough to read whole', function () {
    $problems = [];

    foreach (stylesheetLengths() as $path => $lines) {
        if ($lines > STYLESHEET_LINE_LIMIT) {
            $problems[] = "resources/{$path}: {$lines} lines";
        }
    }

    expect($problems)->toBe([], 'A stylesheet past '.STYLESHEET_LINE_LIMIT." lines: split it by subject.\n".implode("\n", $problems));
});

it('counts a stylesheet\'s last line whether or not a newline ends it', function () {
    expect(stylesheetLineCount(''))->toBe(0)
        ->and(stylesheetLineCount("a {}\n"))->toBe(1)
        ->and(stylesheetLineCount("a {}\nb {}"))->toBe(2)
        ->and(stylesheetLineCount(str_repeat("a {}\n", STYLESHEET_LINE_LIMIT)))->toBe(STYLESHEET_LINE_LIMIT)
        ->and(stylesheetLineCount(str_repeat("a {}\n", STYLESHEET_LINE_LIMIT).'b {}'))->toBe(STYLESHEET_LINE_LIMIT + 1);
});
