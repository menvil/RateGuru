<?php

use App\Models\ProjectSettings;

/*
 * The cookies page lists the cookie that keeps a visitor's Sizes and units:
 * the project's English page gets the row after the content mode one,
 * without its content's translations; a page that has it already, or that
 * the project rewrote without that row, stays as it is.
 */

function scaleCountryCookieRowMigration(): object
{
    return require database_path('migrations/2026_12_20_210100_add_the_scale_country_cookie_to_the_cookies_page.php');
}

it('adds the Sizes and units cookie after the content mode one, dropping the content\'s translations and keeping the titles', function () {
    ProjectSettings::factory()->create(['static_pages' => ['cookies' => [
        'en' => ['title' => 'Cookies', 'content' => cookiesPageWithoutRow('rg_scale_country')],
        'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.'],
    ]]]);

    scaleCountryCookieRowMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['cookies'])->toBe([
        'en' => ['title' => 'Cookies', 'content' => config('static-pages.defaults.cookies.en.content')],
        'de' => ['title' => 'Cookies'],
    ]);
});

it('leaves a page that has the row already, or that the project rewrote without the content mode row', function (string $content) {
    ProjectSettings::factory()->create(['static_pages' => ['cookies' => [
        'en' => ['title' => 'Cookies', 'content' => $content],
        'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.'],
    ]]]);

    scaleCountryCookieRowMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['cookies']['en']['content'])->toBe($content)
        ->and(ProjectSettings::query()->sole()->static_pages['cookies']['de']['content'])->toBe('Übersetzt.');
})->with([
    'already there' => [fn () => config('static-pages.defaults.cookies.en.content')],
    'there in the project\'s own words' => [fn () => str_replace('when you chose one in Sizes and units', 'as you picked it', (string) config('static-pages.defaults.cookies.en.content'))],
    'there unpadded' => [fn () => str_replace('| rg_scale_country |', '|rg_scale_country|', (string) config('static-pages.defaults.cookies.en.content'))],
    'there indented' => [fn () => str_replace('| rg_scale_country |', '  | rg_scale_country |', (string) config('static-pages.defaults.cookies.en.content'))],
    'rewritten' => ['A cookies page the project wrote itself.'],
]);

it('does nothing where there is no project yet', function () {
    scaleCountryCookieRowMigration()->up();

    expect(ProjectSettings::query()->count())->toBe(0);
});
