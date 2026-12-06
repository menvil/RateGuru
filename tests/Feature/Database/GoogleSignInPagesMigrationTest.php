<?php

use App\Models\ProjectSettings;

/*
 * The privacy policy and the cookies page name Google's own sign-in button:
 * the project's English page gets the line in place of the one shipped
 * before, without its content's translations; a page that says it already,
 * or that the project rewrote without that line, stays as it is.
 */

function googleSignInPagesMigration(): object
{
    return require database_path('migrations/2026_12_06_120000_name_google_sign_in_on_the_privacy_and_cookies_pages.php');
}

/** A page as the repository ships it now, with its Google line as it was shipped before. */
function pageBeforeGoogleSignIn(string $page): string
{
    $content = (string) config("static-pages.defaults.{$page}.en.content");

    return match ($page) {
        'privacy' => (string) preg_replace('/(- \*\*Sign-in providers\.\*\* Google and Facebook, when you choose to sign in with them\.).*/', '$1', $content),
        'cookies' => (string) preg_replace("/ Where the site shows Google's own sign-in button or card.*?four weeks\\. Apart from these, the site/", ' The site', $content),
    };
}

it('names Google’s own sign-in on both pages, dropping their content’s translations and keeping the titles', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => ['en' => ['title' => 'Privacy', 'content' => pageBeforeGoogleSignIn('privacy')], 'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.']],
        'cookies' => ['en' => ['title' => 'Cookies', 'content' => pageBeforeGoogleSignIn('cookies')], 'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.']],
    ]]);

    expect(pageBeforeGoogleSignIn('privacy'))->not->toContain('g_state')->not->toContain('Google’s own')
        ->and(pageBeforeGoogleSignIn('cookies'))->not->toContain('g_state');

    googleSignInPagesMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages)->toBe([
        'privacy' => ['en' => ['title' => 'Privacy', 'content' => config('static-pages.defaults.privacy.en.content')], 'de' => ['title' => 'Datenschutz']],
        'cookies' => ['en' => ['title' => 'Cookies', 'content' => config('static-pages.defaults.cookies.en.content')], 'de' => ['title' => 'Cookies']],
    ]);
});

it('leaves a page that says it already, or that the project rewrote without the line, and changes only the other', function () {
    ProjectSettings::factory()->create(['static_pages' => [
        'privacy' => ['en' => ['title' => 'Privacy', 'content' => 'Our own policy.'], 'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.']],
        'cookies' => ['en' => ['title' => 'Cookies', 'content' => config('static-pages.defaults.cookies.en.content')], 'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.']],
    ]]);

    googleSignInPagesMigration()->up();
    googleSignInPagesMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages['privacy']['en']['content'])->toBe('Our own policy.')
        ->and(ProjectSettings::query()->sole()->static_pages['privacy']['de']['content'])->toBe('Übersetzt.')
        ->and(ProjectSettings::query()->sole()->static_pages['cookies']['de']['content'])->toBe('Übersetzt.')
        ->and(substr_count(ProjectSettings::query()->sole()->static_pages['cookies']['en']['content'], 'g_state'))->toBe(1);
});
