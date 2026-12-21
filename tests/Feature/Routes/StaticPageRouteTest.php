<?php

use App\Models\ProjectSettings;
use App\Support\Pages\PageMarkdown;
use App\Support\Settings\ProjectSettingsManager;

/**
 * A static page shows its standard title in the visitor's language — the
 * application's text, `ui.page_titles` — and the content the project stores,
 * as Markdown (PageMarkdown): the visitor's language, otherwise the stored
 * English. config/static-pages.php seeded the content once and is never read
 * for what a page says; a title a project stored earlier is never read at all.
 *
 * Roles, not languages: the language besides English comes from config.
 */

/** The configured pages, as a new project stores them, changed by the callback. */
function storedPages(?Closure $change = null): array
{
    $pages = config('static-pages.defaults');

    if ($change !== null) {
        $change($pages);
    }

    ProjectSettings::factory()->create(['static_pages' => $pages]);
    app(ProjectSettingsManager::class)->flush();

    return $pages;
}

it('serves the public about page with its standard title and stored content', function () {
    $page = storedPages()['about']['en'];

    $this->get(route('pages.about'))
        ->assertOk()
        ->assertSee('data-testid="static-page"', false)
        ->assertSee('<title>About us', false)
        ->assertSee('About us')
        ->assertSee(PageMarkdown::toHtml($page['content'])->toHtml(), false);
});

it('serves legal and contact pages with their standard title and stored content', function (string $routeName, string $pageKey, string $title) {
    $page = storedPages()[$pageKey]['en'];

    $response = $this->get(route($routeName))
        ->assertOk()
        ->assertSee("<title>{$title}", false)
        ->assertSee(PageMarkdown::toHtml($page['content'])->toHtml(), false);

    if ($pageKey === 'contact') {
        $response->assertSee('data-testid="contact-form"', false);
    } else {
        $response->assertSee('data-testid="static-page"', false);
    }
})->with([
    'privacy' => ['pages.privacy', 'privacy', 'Privacy Policy'],
    'terms' => ['pages.terms', 'terms', 'Terms of Use'],
    'cookies' => ['pages.cookies', 'cookies', 'Cookies'],
    'community guidelines' => ['pages.guidelines', 'guidelines', 'Community guidelines'],
    'copyright' => ['pages.copyright', 'copyright', 'Copyright'],
    'contact' => ['pages.contact', 'contact', 'Contact'],
]);

it('publishes a legal or contact page after an administrator supplies content', function (string $routeName, string $pageKey) {
    storedPages(function (array &$pages) use ($pageKey): void {
        $pages[$pageKey]['en'] = ['content' => 'Administrator-managed content.'];
    });

    $this->get(route($routeName))
        ->assertOk()
        ->assertSee(__("ui.page_titles.{$pageKey}"))
        ->assertSee('Administrator-managed content.');
})->with([
    'privacy' => ['pages.privacy', 'privacy'],
    'terms' => ['pages.terms', 'terms'],
    'contact' => ['pages.contact', 'contact'],
]);

it('renders a static page in the selected locale: its title from the release, its content from the project', function (string $locale) {
    $page = storedPages(function (array &$pages): void {
        $pages = staticPagesTranslatedInto(translatedLocales());
    })['about'][$locale];
    offerEveryInstalledLocale();
    $title = trans('ui.page_titles.about', [], $locale);

    expect($title)->not->toBe('About us')->not->toBe('ui.page_titles.about');

    $this->withSession(['locale' => $locale])
        ->get(route('pages.about'))
        ->assertOk()
        ->assertSee($title)
        ->assertSee(PageMarkdown::toHtml($page['content'])->toHtml(), false);
})->with(representativeTranslatedLocales());

it('shows the standard title in the visitor\'s language even where the project stores a title of its own', function () {
    // Titles a project stored before they became application text stay in the
    // row: nothing reads them, in English or in any other language.
    [$target] = twoTranslatedLocales();
    storedPages(function (array &$pages) use ($target): void {
        $pages['about']['en']['title'] = 'An English title the project stored';
        $pages['about'][$target] = ['title' => 'A translated title the project stored', 'content' => 'Content an administrator wrote.'];
    });

    $this->get(route('pages.about'))
        ->assertOk()
        ->assertSee('About us')
        ->assertDontSee('An English title the project stored');

    $this->withSession(['locale' => $target])
        ->get(route('pages.about'))
        ->assertOk()
        ->assertSee(trans('ui.page_titles.about', [], $target))
        ->assertSee('Content an administrator wrote.')
        ->assertDontSee('A translated title the project stored')
        ->assertDontSee('An English title the project stored');
});

it('shows the stored English content where the language has none of its own', function (array $localized) {
    [$target] = twoTranslatedLocales();
    $pages = storedPages(function (array &$pages) use ($target, $localized): void {
        $pages['about'][$target] = $localized;
    });

    $content = $localized['content'] ?? null;

    $this->withSession(['locale' => $target])
        ->get(route('pages.about'))
        ->assertOk()
        ->assertSee(trans('ui.page_titles.about', [], $target))
        ->assertSee(PageMarkdown::toHtml(is_string($content) && trim($content) !== '' ? $content : $pages['about']['en']['content'])->toHtml(), false);
})->with([
    'content of its own' => [['content' => 'Content of its own']],
    'missing content' => [['title' => 'A title left from before']],
    'blank content' => [['content' => '  ']],
    'nothing at all' => [[]],
]);

it('shows the stored English rather than the repository translation a language is missing', function () {
    // The repository ships this language; the project does not have it.
    [$target] = twoTranslatedLocales();
    $pages = storedPages();
    shipRepositoryContentTranslatedInto([$target]);

    $this->withSession(['locale' => $target])
        ->get(route('pages.about'))
        ->assertOk()
        ->assertSee(PageMarkdown::toHtml($pages['about']['en']['content'])->toHtml(), false)
        ->assertDontSee("[{$target}]");
});

it('keeps showing the stored content after the repository content changes', function () {
    [$target] = twoTranslatedLocales();
    $pages = storedPages(function (array &$pages) use ($target): void {
        $pages = staticPagesTranslatedInto([$target]);
    });

    config([
        'static-pages.defaults.about.en.content' => 'New English content in a later release',
        "static-pages.defaults.about.{$target}.content" => 'A new translation in a later release',
    ]);

    $this->get(route('pages.about'))->assertOk()
        ->assertSee(PageMarkdown::toHtml($pages['about']['en']['content'])->toHtml(), false)
        ->assertDontSee('New English content in a later release');

    $this->withSession(['locale' => $target])->get(route('pages.about'))->assertOk()
        ->assertSee(PageMarkdown::toHtml($pages['about'][$target]['content'])->toHtml(), false)
        ->assertDontSee('A new translation in a later release');
});

it('shows a built-in page the project stores nothing for under its title, its content empty rather than from config', function () {
    storedPages(function (array &$pages): void {
        unset($pages['about']);
    });

    $firstLine = strtok((string) config('static-pages.defaults.about.en.content'), "\n");

    $this->get(route('pages.about'))
        ->assertOk()
        ->assertSee('About us')
        ->assertDontSee($firstLine);
});

it('refuses a page the application does not have', function () {
    storedPages();

    expect(fn () => app(ProjectSettingsManager::class)->current()->staticPage('imprint'))
        ->toThrow(InvalidArgumentException::class, 'imprint');
});

it('links the sidebar footer to every static page', function () {
    $this->get(route('feed'))
        ->assertOk()
        ->assertSee('href="'.route('pages.about').'"', false)
        ->assertSee('href="'.route('pages.terms').'"', false)
        ->assertSee('href="'.route('pages.privacy').'"', false)
        ->assertSee('href="'.route('pages.cookies').'"', false)
        ->assertSee('href="'.route('pages.guidelines').'"', false)
        ->assertSee('href="'.route('pages.copyright').'"', false)
        ->assertSee('href="'.route('pages.contact').'"', false);
});

it('gives each static page its own footer label in every language', function () {
    foreach (glob(lang_path('*/ui.php')) as $file) {
        $nav = require $file;
        $labels = array_map(fn (string $key): string => mb_strtolower($nav['nav'][$key]), ['about', 'privacy', 'terms', 'cookies', 'guidelines', 'copyright', 'contact']);

        expect(array_unique($labels))->toHaveCount(count($labels), basename(dirname($file)).' shows two static pages under one footer label');
    }
});

it('links the legal pages to one another and to the contact page, every link one of the site’s own pages', function () {
    $pages = storedPages();
    // The Notifications page too: where the privacy and cookies pages send a person to turn notifications off.
    $routes = collect(['pages.about', 'pages.privacy', 'pages.terms', 'pages.cookies', 'pages.guidelines', 'pages.copyright', 'pages.contact', 'push.settings'])->map(fn (string $name): string => parse_url(route($name), PHP_URL_PATH))->all();

    foreach (['about', 'privacy', 'terms', 'cookies', 'guidelines', 'copyright'] as $key) {
        preg_match_all('/\]\((\/[a-z-]*)\)/', $pages[$key]['en']['content'], $links);

        expect($links[1])->not->toBeEmpty("The {$key} page links nowhere")
            ->and(array_diff($links[1], $routes))->toBe([], "The {$key} page links to a page the site does not have");
    }
});

it('names every static page in every language, each by a title of its own', function () {
    $pages = array_keys(config('static-pages.defaults'));

    expect(trans('ui.page_titles', [], 'en'))->toBe([
        'about' => 'About us',
        'privacy' => 'Privacy Policy',
        'cookies' => 'Cookies',
        'terms' => 'Terms of Use',
        'guidelines' => 'Community guidelines',
        'copyright' => 'Copyright',
        'contact' => 'Contact',
    ]);

    foreach (glob(lang_path('*/ui.php')) as $file) {
        $locale = basename(dirname($file));
        $titles = (require $file)['page_titles'] ?? null;

        expect($titles)->toBeArray("{$locale}/ui.php has no page_titles")
            ->and(array_keys($titles))->toEqualCanonicalizing($pages, "{$locale}/ui.php does not title exactly the built-in pages");

        foreach ($titles as $page => $title) {
            expect($title)->toBeString()->and(trim((string) $title))->not->toBe('', "{$locale}/ui.php leaves the {$page} page without a title");
        }

        expect(array_unique(array_map(mb_strtolower(...), $titles)))->toHaveCount(count($titles), "{$locale} gives two static pages one title");
    }
});
