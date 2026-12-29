<?php

use App\Support\Locale\LanguageRules;
use App\Support\Locale\LocalNumber;
use Carbon\Carbon;

/**
 * The plural rule and the date words of every installed language: Laravel's
 * and Carbon's own tables, told by LanguageRules about the languages they do
 * not cover by code.
 */
function pluralForm(string $line, int $number, string $locale): string
{
    return app('translator')->getSelector()->choose($line, $number, $locale);
}

it('picks Montenegrin plural forms by Serbian rule, not always the first', function (int $number, string $form) {
    expect(pluralForm('one|few|many', $number, 'cnr'))->toBe($form)
        ->and(pluralForm('one|few|many', $number, 'sr'))->toBe($form);
})->with([
    [1, 'one'], [21, 'one'], [2, 'few'], [4, 'few'], [22, 'few'],
    [5, 'many'], [11, 'many'], [12, 'many'], [0, 'many'],
]);

it('gives a number ending in 1 the first form in Icelandic and Macedonian, and 11 the other', function (string $locale, int $number, string $form) {
    expect(pluralForm('one|other', $number, $locale))->toBe($form);
})->with(array_keys(LanguageRules::FIRST_FORM_BUT_ELEVEN))->with([
    [1, 'one'], [21, 'one'], [31, 'one'], [101, 'one'],
    [0, 'other'], [2, 'other'], [11, 'other'], [12, 'other'], [111, 'other'], [211, 'other'],
]);

it('writes a count as the reader\'s language does, in the digits of the rest of the site', function (string $locale, string $written) {
    app()->setLocale($locale);

    expect(LocalNumber::format(1234))->toBe($written);
})->with([
    ['en', '1,234'], ['hi', '1,234'], ['de', '1.234'], ['tr', '1.234'], ['es', '1.234'], ['it', '1.234'], ['cnr', '1.234'],
    ['ru', "1\u{a0}234"], ['uk', "1\u{a0}234"], ['fr', "1\u{202f}234"], ['bn', '1,234'], ['ar', '1,234'],
]);

it('groups a large count by the reader\'s language too: Hindi in lakhs', function (string $locale, string $written) {
    app()->setLocale($locale);

    expect(LocalNumber::format(1234567))->toBe($written);
})->with([['en', '1,234,567'], ['hi', '12,34,567'], ['de', '1.234.567']]);

it('writes a share as the reader\'s language does, a whole one without its decimals, the percent sign where the language puts it', function (string $locale, string $share, string $whole, string $percent) {
    app()->setLocale($locale);

    expect(LocalNumber::decimal(87.5, 1))->toBe($share)
        ->and(LocalNumber::decimal(90.0, 1))->toBe($whole)
        ->and(LocalNumber::percent(87.5, 1))->toBe($percent);
})->with([
    ['en', '87.5', '90', '87.5%'],
    ['de', '87,5', '90', "87,5\u{a0}%"],
    ['ru', '87,5', '90', "87,5\u{a0}%"],
    ['tr', '87,5', '90', '%87,5'],
    ['cnr', '87,5', '90', '87,5%'],
]);

it('rounds a share with its percent sign as it rounds one without', function () {
    app()->setLocale('en');

    expect(LocalNumber::percent(87.35, 1))->toBe('87.4%')
        ->and(LocalNumber::decimal(87.35, 1))->toBe('87.4');
});

it('writes a count in the language named, for a text that goes to someone else', function () {
    app()->setLocale('en');

    expect(LocalNumber::format(1234, 'de'))->toBe('1.234')
        ->and(LocalNumber::format(1234, 'ru'))->toBe("1\u{a0}234")
        ->and(LocalNumber::format(1234))->toBe('1,234');
});

it('puts between the things of a list what the reader\'s language does', function (string $locale, string $listed) {
    app()->setLocale($locale);

    expect(LanguageRules::listed(['1', '2', '3']))->toBe($listed);
})->with([['en', '1, 2, 3'], ['ru', '1, 2, 3'], ['ar', '1، 2، 3'], ['ja', '1、2、3']]);

it('knows a plural rule for every installed language, by its own code or a shared one', function (string $locale) {
    $rules = (string) file_get_contents(base_path('vendor/laravel/framework/src/Illuminate/Translation/MessageSelector.php'));

    // Without one Laravel gives every number the first form, silently.
    expect($rules)->toContain("case '".LanguageRules::pluralLocale($locale)."':");
})->with(supportedLocales());

it('writes Serbian dates in Cyrillic and Montenegrin ones in Montenegrin Latin', function () {
    $twoHoursAgo = fn (): string => Carbon::now()->subHours(2)->diffForHumans();

    app()->setLocale('sr');
    expect($twoHoursAgo())->toBe('пре 2 сата');

    app()->setLocale('cnr');
    expect($twoHoursAgo())->toBe('prije 2 sata');

    app()->setLocale('en');
    expect($twoHoursAgo())->toBe('2 hours ago');
});

it('has Carbon date words for every installed language', function (string $locale) {
    expect(Carbon::getAvailableLocales())->toContain(LanguageRules::dateLocale($locale));
})->with(supportedLocales());
