<?php

use App\Models\ProjectSettings;
use Illuminate\Support\Facades\DB;

/*
 * A project seeded before the pages were written, as every running one was,
 * still showed a placeholder the replacement of the written pages did not
 * know. Every placeholder ever seeded now gives way to the written text,
 * without its translations; what the project wrote stays, and the pages it
 * never had come from the backfill every deploy runs.
 */

function everyStaticPagePlaceholderMigration(): object
{
    return require database_path('migrations/2026_12_01_150000_replace_every_placeholder_the_static_pages_were_seeded_with.php');
}

/** @return array<string, mixed> */
function writtenStaticPageText(string $page): array
{
    return config("static-pages.defaults.{$page}.en");
}

it('replaces the placeholders that named the generic brand and the brand title above them, removing their translations', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'about' => [
            'en' => ['title' => 'About RateGuru', 'content' => 'RateGuru is a community for publishing posts, comparing opinions, and discovering how other people rate the things that interest them. This placeholder can be replaced by an administrator.'],
            'ru' => ['title' => 'О RateGuru', 'content' => 'RateGuru — это сообщество.'],
        ],
        'privacy' => [
            'en' => ['title' => 'Privacy Policy', 'content' => 'The RateGuru privacy policy is being prepared. An administrator can replace this temporary text with the approved policy for every supported language.'],
            'de' => ['title' => 'Datenschutzerklärung', 'content' => 'Die Datenschutzerklärung von RateGuru wird derzeit vorbereitet.'],
        ],
        'terms' => ['en' => ['title' => 'Terms of Use', 'content' => 'This is a placeholder for the RateGuru terms of use. An administrator can replace it with the complete terms for every supported language.']],
        'contact' => ['en' => ['title' => 'Contact', 'content' => 'Use the form below to contact the RateGuru administration.']],
    ]]);

    everyStaticPagePlaceholderMigration()->up();

    $pages = ProjectSettings::query()->sole()->static_pages;

    // The brand title gets the title the migration shipped, written into it rather than read from config.
    expect($pages['about'])->toEqual(['en' => ['title' => 'About us', 'content' => writtenStaticPageText('about')['content']]])
        ->and($pages['privacy'])->toBe(['en' => ['title' => 'Privacy Policy', 'content' => writtenStaticPageText('privacy')['content']], 'de' => ['title' => 'Datenschutzerklärung']])
        ->and($pages['terms']['en']['content'])->toBe(writtenStaticPageText('terms')['content'])
        ->and($pages['contact']['en']['content'])->toBe(writtenStaticPageText('contact')['content'])
        // The written text as it stands now, with what later changes added to it.
        ->and($pages['privacy']['en']['content'])->toContain('Content rating')
        // The pages the project never had are the backfill's.
        ->and($pages)->not->toHaveKey('cookies');
});

it('replaces the placeholders that named no site', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'about' => ['en' => ['title' => 'About us', 'content' => 'This is a community for publishing posts, comparing opinions, and discovering how other people rate the things that interest them. This placeholder can be replaced by an administrator.']],
        'terms' => ['en' => ['title' => 'Terms of Use', 'content' => 'The terms of use are being prepared. An administrator can replace this temporary text with the approved terms for every supported language.']],
    ]]);

    everyStaticPagePlaceholderMigration()->up();

    $pages = ProjectSettings::query()->sole()->static_pages;

    expect($pages['about']['en'])->toBe(['title' => 'About us', 'content' => writtenStaticPageText('about')['content']])
        ->and($pages['terms']['en']['content'])->toBe(writtenStaticPageText('terms')['content']);
});

it('leaves a page the project wrote, with its translations, the brand title above it included', function () {
    $own = [
        'about' => [
            'en' => ['title' => 'About RateGuru', 'content' => 'A page the project wrote.'],
            'ru' => ['title' => 'О RateGuru', 'content' => 'Страница, которую написал проект.'],
        ],
        'privacy' => ['en' => ['title' => 'Privacy Policy', 'content' => 'A policy the project wrote.']],
    ];
    ProjectSettings::factory()->create(['static_pages' => $own]);

    everyStaticPagePlaceholderMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages)->toBe($own);
});

it('leaves pages it cannot read, and does nothing where there is no project yet', function (?string $stored) {
    everyStaticPagePlaceholderMigration()->up();

    expect(ProjectSettings::query()->count())->toBe(0);

    ProjectSettings::factory()->create();
    DB::table('project_settings')->where('id', 1)->update(['static_pages' => $stored]);

    everyStaticPagePlaceholderMigration()->up();

    expect(DB::table('project_settings')->where('id', 1)->value('static_pages'))->toBe($stored);
})->with([
    'none' => [null],
    'a list' => ['["about"]'],
    'a scalar' => ['"about"'],
]);

it('shows the written pages once a deploy has run the migration and the backfill, the pages the project never had included', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => ['en' => ['title' => 'Privacy Policy', 'content' => 'The RateGuru privacy policy is being prepared. An administrator can replace this temporary text with the approved policy for every supported language.']],
    ]]);

    everyStaticPagePlaceholderMigration()->up();
    $this->artisan('rateguru:translations:backfill')->assertSuccessful();

    $this->get('/privacy')->assertOk()->assertDontSee('is being prepared')->assertSee('Content rating');
    $this->get('/guidelines')->assertOk()->assertSee('Community guidelines')->assertSee('Adults only, and only with consent');
    $this->get('/cookies')->assertOk()->assertSee('rg_content_mode');
});
