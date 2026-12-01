<?php

use App\Models\ProjectSettings;

/*
 * The cookies page lists the cookie that keeps a visitor's content mode: the
 * project's English page gets the row after the measurement one, without its
 * content's translations; a page that has it already, or that the project
 * rewrote without that row, stays as it is.
 */

function contentModeCookieRowMigration(): object
{
    return require database_path('migrations/2026_11_30_160000_add_the_content_mode_cookie_to_the_cookies_page.php');
}

function cookiesPageWithoutTheContentModeRow(): string
{
    return implode("\n", array_filter(
        explode("\n", (string) config('static-pages.defaults.cookies.en.content')),
        fn (string $line): bool => ! str_starts_with($line, '| rg_content_mode |'),
    ));
}

it('adds the content mode cookie after the measurement one, dropping the content\'s translations and keeping the titles', function () {
    ProjectSettings::factory()->create(['static_pages' => ['cookies' => [
        'en' => ['title' => 'Cookies', 'content' => cookiesPageWithoutTheContentModeRow()],
        'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.'],
    ]]]);

    contentModeCookieRowMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['cookies'])->toBe([
        'en' => ['title' => 'Cookies', 'content' => config('static-pages.defaults.cookies.en.content')],
        'de' => ['title' => 'Cookies'],
    ]);
});

it('adds it into a page the project edited elsewhere, where the measurement row is still as shipped', function () {
    $edited = cookiesPageWithoutTheContentModeRow()."\n\nA paragraph the project added.";
    ProjectSettings::factory()->create(['static_pages' => ['cookies' => ['en' => ['title' => 'Cookies', 'content' => $edited]]]]);

    contentModeCookieRowMigration()->up();

    $content = ProjectSettings::query()->sole()->static_pages['cookies']['en']['content'];
    expect($content)->toContain("turned measurement off | 1 year |\n| rg_content_mode |")
        ->toEndWith('A paragraph the project added.')
        ->and(substr_count($content, '| rg_content_mode |'))->toBe(1);
});

it('leaves a page that has the row already, or that the project rewrote without the measurement row', function (string $content) {
    ProjectSettings::factory()->create(['static_pages' => ['cookies' => [
        'en' => ['title' => 'Cookies', 'content' => $content],
        'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.'],
    ]]]);

    contentModeCookieRowMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['cookies']['en']['content'])->toBe($content)
        ->and(ProjectSettings::query()->sole()->static_pages['cookies']['de']['content'])->toBe('Übersetzt.');
})->with([
    'already there' => [fn () => config('static-pages.defaults.cookies.en.content')],
    'rewritten' => ['A cookies page the project wrote itself.'],
]);

it('does nothing where there is no project yet', function () {
    contentModeCookieRowMigration()->up();

    expect(ProjectSettings::query()->count())->toBe(0);
});
