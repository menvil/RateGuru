<?php

use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;

/*
 * What tabs and search results call each page (docs/architecture/seo.md,
 * "Titles and descriptions"): every title ends with the site's name, the
 * home page's is the name and the tagline, and the descriptions are the
 * project's own words or the translated ones for the kind of page.
 */

beforeEach(function () {
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill([
        'site_name' => 'Pawrank',
        'site_tagline' => 'Rate every pet',
        'site_description' => "The friendliest place\n to rate pets.",
        'site_description_translations' => ['de' => 'Der freundlichste Ort, um Haustiere zu bewerten.'],
        'enabled_locales' => supportedLocales(),
    ])->save();
    app(ProjectSettingsManager::class)->flush();
});

function pageTitle(string $html): string
{
    preg_match('/<title>(.*?)<\/title>/s', $html, $title);

    return html_entity_decode($title[1] ?? '', ENT_QUOTES | ENT_HTML5);
}

function pageDescription(string $html): ?string
{
    return preg_match('/<meta name="description" content="([^"]*)">/', $html, $description) === 1
        ? html_entity_decode($description[1], ENT_QUOTES | ENT_HTML5)
        : null;
}

it('calls the home page by the site and its tagline, and describes it in the project\'s own words', function () {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect(pageTitle($html))->toBe('Pawrank — Rate every pet')
        ->and(pageDescription($html))->toBe('The friendliest place to rate pets.');

    $later = (string) $this->get('/?page=2')->getContent();

    expect(pageTitle($later))->toBe('Page 2 · Pawrank');
});

it('describes the home page in the visitor\'s language', function () {
    $html = (string) $this->withHeader('Accept-Language', 'de')->get('/')->assertOk()->getContent();

    expect(pageDescription($html))->toBe('Der freundlichste Ort, um Haustiere zu bewerten.');
});

it('names and describes a profile by its member, in their own words when they wrote some', function () {
    User::factory()->create(['username' => 'mia', 'display_name' => 'Mia', 'bio' => null]);
    User::factory()->create(['username' => 'leo', 'display_name' => 'Leo', 'bio' => 'I rate cats.']);

    $mia = (string) $this->get('/u/mia')->assertOk()->getContent();

    expect(pageTitle($mia))->toBe('Mia (@mia) · Pawrank')
        ->and(pageDescription($mia))->toBe('Posts by Mia (@mia) on Pawrank.')
        ->and(pageDescription((string) $this->get('/u/leo')->getContent()))->toBe('I rate cats.');
});

it('names and describes the static pages, in the visitor\'s language too', function () {
    $html = (string) $this->get('/privacy')->assertOk()->getContent();

    expect(pageTitle($html))->toEndWith(' · Pawrank')
        ->and(pageDescription($html))->toBe('What Pawrank keeps about you, why, and for how long.')
        ->and(pageDescription((string) $this->withHeader('Accept-Language', 'de')->get('/terms')->getContent()))->toBe('Die Nutzungsbedingungen von Pawrank.');
});

it('names the pages that had only the site\'s name', function (string $path, string $title, bool $member) {
    if ($member) {
        $this->actingAs(User::factory()->create());
    }

    expect(pageTitle((string) $this->get($path)->getContent()))->toBe($title.' · Pawrank');
})->with([
    'signing in' => ['/login', 'Log in', false],
    'signing up' => ['/register', 'Sign up', false],
    'notifications' => ['/notifications', 'Notifications', false],
    'recently deleted' => ['/account/posts/deleted', 'Recently Deleted', true],
    'a missing page' => ['/no-such-page', 'Page not found', false],
]);

it('keeps a post\'s title, and tells a post without a description apart by its title', function () {
    $post = Post::factory()->published()->create(['title' => 'Sleepy fox', 'description' => null]);

    $html = (string) $this->get(route('posts.show', $post))->assertOk()->getContent();

    expect(pageTitle($html))->toBe('Sleepy fox · Pawrank')
        ->and(pageDescription($html))->toBe('Sleepy fox — see and rate this post on Pawrank.')
        ->and(substr_count($html, '<meta name="description"'))->toBe(1);
});

it('reads a description of spaces alone as none, and a title of several lines as one', function () {
    $post = Post::factory()->published()->create(['title' => "Sleepy\nfox", 'description' => "\u{00A0} \u{2003}"]);

    expect(pageDescription((string) $this->get(route('posts.show', $post))->assertOk()->getContent()))
        ->toBe('Sleepy fox — see and rate this post on Pawrank.');
});
