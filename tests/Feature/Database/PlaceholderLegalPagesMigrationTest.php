<?php

use App\Models\ProjectSettings;

/*
 * A project still showing the placeholders it was seeded with before the
 * site had its pages written gets the text the repository ships now, without
 * the placeholder's translations; a page the project wrote itself stays.
 */

function placeholderLegalPagesMigration(): object
{
    return require database_path('migrations/2026_11_29_110000_replace_placeholder_legal_pages_in_project_settings.php');
}

it('puts the written content in place of the untouched placeholders, dropping the content’s translations, keeping every title, and leaves a page the project wrote', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => [
            'en' => ['title' => 'Our privacy promise', 'content' => 'The privacy policy is being prepared. An administrator can replace this temporary text with the approved policy for every supported language.'],
            'de' => ['title' => 'Datenschutz', 'content' => 'Die Datenschutzerklärung wird vorbereitet.'],
        ],
        'terms' => ['en' => ['title' => 'Our terms', 'content' => 'Terms the project wrote.']],
        'contact' => ['en' => ['title' => 'Contact', 'content' => 'Use the form below to contact the site administration.']],
    ]]);

    placeholderLegalPagesMigration()->up();

    $pages = ProjectSettings::query()->sole()->static_pages;

    expect($pages['privacy'])->toBe(['en' => ['title' => 'Our privacy promise', 'content' => config('static-pages.defaults.privacy.en.content')], 'de' => ['title' => 'Datenschutz']])
        ->and($pages['terms'])->toBe(['en' => ['title' => 'Our terms', 'content' => 'Terms the project wrote.']])
        ->and($pages['contact']['en']['content'])->toBe('Use the form below to contact the site administration.')
        ->and($pages)->not->toHaveKey('about');
});

it('does nothing where there is no project yet', function () {
    placeholderLegalPagesMigration()->up();

    expect(ProjectSettings::query()->count())->toBe(0);
});
