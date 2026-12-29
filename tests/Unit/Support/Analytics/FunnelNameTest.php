<?php

use App\Support\Analytics\Funnels\FunnelName;

/*
 * A funnel's name: kept in one form however it was typed, told from another
 * as it looks in any script's case, and numbered for a copy — the number a
 * name ends in replaced only when it counted copies already.
 */
it('keeps a name in one form', function (string $typed, string $kept) {
    expect(FunnelName::tidy($typed))->toBe($kept);
})->with([
    'spaces, tabs and line breaks' => ["  Ad to\n sign-up\t", 'Ad to sign-up'],
    'characters nobody sees' => ["Ad \u{200b} to\u{a0}sign-up\u{feff}", 'Ad to sign-up'],
    'a letter written two ways' => ["Cafe\u{301}", "Caf\u{e9}"],
    'a nought' => ['0', '0'],
    'nothing to see' => [" \u{200b} ", ''],
    'what is no text at all' => ["\xff", ''],
]);

it('finds a name taken in any case of any script', function (string $name, bool $taken) {
    expect(FunnelName::isTaken($name, ['To an account', 'Ο δρόμος', '7']))->toBe($taken);
})->with([['TO AN ACCOUNT', true], ['Ο ΔΡΌΜΟΣ', true], ['7', true], ['To an account 2', false], ['', false]]);

it('numbers a copy with the first number free', function (string $name, array $taken, string $free) {
    expect(FunnelName::free($name, $taken))->toBe($free);
})->with([
    ['Mine', [], 'Mine'],
    ['Mine', ['mine'], 'Mine 2'],
    ['Mine', ['Mine', 'Mine 2', 'MINE 3'], 'Mine 4'],
    ['Mine 2', ['Mine', 'Mine 2'], 'Mine 3'],
    ['Round 8', ['Round 8'], 'Round 8 2'],
    ['Round 8', ['Round 8', 'Round'], 'Round 2'],
    [str_repeat('a', 120), [str_repeat('a', 120)], str_repeat('a', 115).' 2'],
    [str_repeat('a', 114).' abcde', [str_repeat('a', 114).' abcde', str_repeat('a', 114).' 2'], str_repeat('a', 114).' 3'],
]);
