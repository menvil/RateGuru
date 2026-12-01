<?php

use App\Models\ProjectSettings;

/*
 * The privacy policy names the content rating that may send a picture to
 * OpenAI: the project's English policy gets the line after the bot
 * protection one, without its content's translations; a policy that has it
 * already, or that the project rewrote without that line, stays as it is.
 */

function contentRatingPrivacyLineMigration(): object
{
    return require database_path('migrations/2026_11_30_140000_add_content_rating_to_the_privacy_policy.php');
}

function privacyWithoutTheContentRatingLine(): string
{
    return implode("\n", array_filter(
        explode("\n", (string) config('static-pages.defaults.privacy.en.content')),
        fn (string $line): bool => ! str_starts_with($line, '- **Content rating.**'),
    ));
}

it('adds the content rating line after the bot protection one, dropping the content\'s translations and keeping the titles', function () {
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => [
        'en' => ['title' => 'Privacy Policy', 'content' => privacyWithoutTheContentRatingLine()],
        'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.'],
    ]]]);

    contentRatingPrivacyLineMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['privacy'])->toBe([
        'en' => ['title' => 'Privacy Policy', 'content' => config('static-pages.defaults.privacy.en.content')],
        'de' => ['title' => 'Datenschutz'],
    ]);
});

it('adds it into a policy the project edited elsewhere, where the bot protection line is still as shipped', function () {
    $edited = privacyWithoutTheContentRatingLine()."\n\nA paragraph the project added.";
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => ['en' => ['title' => 'Privacy Policy', 'content' => $edited]]]]);

    contentRatingPrivacyLineMigration()->up();

    $content = ProjectSettings::query()->sole()->static_pages['privacy']['en']['content'];
    expect($content)->toContain("Turnstile on the email sign-up form.\n- **Content rating.**")
        ->toEndWith('A paragraph the project added.')
        ->and(substr_count($content, '- **Content rating.**'))->toBe(1);
});

it('leaves a policy that has the line already, or that the project rewrote without the bot protection line', function (string $content) {
    ProjectSettings::factory()->create(['static_pages' => ['privacy' => [
        'en' => ['title' => 'Privacy Policy', 'content' => $content],
        'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.'],
    ]]]);

    contentRatingPrivacyLineMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['privacy']['en']['content'])->toBe($content)
        ->and(ProjectSettings::query()->sole()->static_pages['privacy']['de']['content'])->toBe('Übersetzt.');
})->with([
    'already there' => [fn () => config('static-pages.defaults.privacy.en.content')],
    'rewritten' => ['A privacy policy the project wrote itself.'],
]);

it('does nothing where there is no project yet', function () {
    contentRatingPrivacyLineMigration()->up();

    expect(ProjectSettings::query()->count())->toBe(0);
});
