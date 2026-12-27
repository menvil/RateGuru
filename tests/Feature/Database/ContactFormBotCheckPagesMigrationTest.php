<?php

use App\Models\ProjectSettings;

/*
 * The privacy policy and the cookies page name the contact form beside the
 * sign-up form where they speak of Cloudflare's bot check, wherever they still
 * say it as shipped; their translations stay.
 */

function contactFormBotCheckMigration(): object
{
    return require database_path('migrations/2026_12_23_100000_name_the_contact_forms_bot_check_on_the_privacy_and_cookies_pages.php');
}

it('names the contact form on both pages and keeps their translations, once', function () {
    ProjectSettings::factory()->create(['static_pages' => $before = [
        'privacy' => ['en' => ['title' => 'Privacy', 'content' => pageBeforeContactFormBotCheck('privacy')], 'de' => ['title' => 'Datenschutz', 'content' => 'Übersetzt.']],
        'cookies' => ['en' => ['title' => 'Cookies', 'content' => pageBeforeContactFormBotCheck('cookies')], 'de' => ['title' => 'Cookies', 'content' => 'Übersetzt.']],
    ]]);
    expect($before['privacy']['en']['content'])->not->toContain('on the contact form');

    contactFormBotCheckMigration()->up();
    contactFormBotCheckMigration()->up();

    foreach (['privacy', 'cookies'] as $page) {
        $before[$page]['en']['content'] = config("static-pages.defaults.{$page}.en.content");
    }

    expect(ProjectSettings::query()->sole()->static_pages)->toBe($before);
});

it('leaves a page the project rewrote as it is, and a site without settings', function () {
    contactFormBotCheckMigration()->up();
    ProjectSettings::factory()->create(['static_pages' => $pages = ['privacy' => ['en' => ['title' => 'Privacy', 'content' => 'Our own policy.']]]]);

    contactFormBotCheckMigration()->up();

    expect(ProjectSettings::query()->sole()->static_pages)->toBe($pages);
});
