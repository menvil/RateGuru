<?php

use App\Actions\Translations\MarkSiteTextReviewedAction;
use App\Actions\Translations\ReopenSiteTextReviewAction;
use App\Enums\UserRole;
use App\Exceptions\Translations\CannotReviewSiteTextException;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\Category;
use App\Models\ProjectSettings;
use App\Models\SiteTextReview;
use App\Models\User;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Translation Center's site texts: the application's own lines, English
 * beside one target language, read only. The server sends every line once, as
 * data, and the browser draws a page of rows from it (the Browser tests watch
 * that); these tests read the data and the screen the page renders, and call
 * it the way the browser does — and the way no browser would.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
});

afterEach(fn () => removeCatalogScratchDirectory($this));

function siteTexts(mixed $locale = null, array $query = []): Testable
{
    return Livewire::withQueryParams(array_filter(['locale' => $locale, ...$query], fn (mixed $value): bool => $value !== null))
        ->test(SiteTextsPage::class);
}

/** One line as the page sends it to the browser, or null when the page does not list it. */
function siteTextLine(Testable $page, string $key): ?array
{
    return collect($page->viewData('lines'))->firstWhere('key', $key);
}

/** @return list<array<string, mixed>> every line, as the browser reads them from the page */
function siteTextLinesSent(string $html): array
{
    $script = livewireDom($html)->query('//script[@type="application/json"][@data-site-texts]')->item(0);

    return $script instanceof DOMElement ? json_decode((string) $script->textContent, true, flags: JSON_THROW_ON_ERROR) : [];
}

/** The HTML without what only the browser draws — every <template>, the nested ones first. */
function withoutTemplates(string $html): string
{
    do {
        $html = (string) preg_replace('#<template\b[^>]*>(?:(?!<template\b).)*?</template>#s', '', $html, -1, $count);
    } while ($count > 0);

    return $html;
}

/** @return list<string> the keys the page lists, in its order */
function siteTextKeys(Testable $page): array
{
    return array_column($page->viewData('lines'), 'key');
}

/** @return list<string> the texts of a line's forms in one language, as its row draws them */
function siteTextForms(?array $line, string $language): array
{
    return array_column($line[$language] ?? [], 'text');
}

it('is for administrators and translators, as the rest of Translation Center is', function () {
    $this->get(SiteTextsPage::getUrl())->assertOk();
    $this->actingAs(User::factory()->translator()->create())->get(SiteTextsPage::getUrl())->assertOk();

    foreach ([User::factory()->moderator()->create(), User::factory()->create()] as $user) {
        $this->actingAs($user)->get(SiteTextsPage::getUrl())->assertForbidden();
    }
});

it('stops answering an administrator who loses the role', function () {
    $page = siteTexts('bg');
    $mail = siteTexts('bg');

    auth()->user()->update(['role' => UserRole::Moderator]);

    $page->call('context', 'ui.nav.hot', 'bg')->assertForbidden();
    $mail->call('mailPreview', 'mail.verify.action', 'bg')->assertForbidden();
});

it('draws the screen in Admin v2, no field bound to Livewire: what is typed stays in the browser until sent', function () {
    $html = $this->get(SiteTextsPage::getUrl(['locale' => 'bg']))->assertOk()->getContent();

    expect($html)
        ->toContain('rg-admin-translation-center__header')
        ->toContain('role="table"')
        ->toContain('rg-admin-main')
        ->not->toContain('fi-ta-')
        ->not->toContain('fi-header-heading')
        ->and(substr_count($html, '<h1'))->toBe(1);

    $views = collect(File::allFiles(resource_path('views/filament/pages/site-texts')))
        ->map(fn (SplFileInfo $file): string => $file->getContents())
        ->push((string) file_get_contents(resource_path('views/filament/pages/site-texts.blade.php')))
        ->implode("\n");

    // The suggestion form's fields are the browser's, drawn only when a line is being written to.
    expect($views)->not->toContain('wire:model')
        ->and(siteTexts('bg')->html())->not->toContain('<input type="text" lang=')
        ->and(withoutTemplates(siteTexts('bg')->html()))->not->toContain('<textarea');
});

it('keeps Translation Center the current item in the navigation', function () {
    $html = $this->get(SiteTextsPage::getUrl(['locale' => 'bg']))->assertOk()->getContent();

    $dom = new DOMDocument;
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);
    $current = $xpath->query('//nav[@aria-label="Admin navigation"]//a[@aria-current="page"]');

    expect($current->length)->toBe(1)
        ->and(trim((string) $xpath->query('.//span[contains(@class, "rg-admin-nav-item__label")]', $current->item(0))->item(0)?->textContent))->toBe('Translation Center');
});

it('links its two lists in the language being shown, each with how many it lists', function () {
    $sites = $this->get(SiteTextsPage::getUrl(['locale' => 'bg']))->assertOk()->getContent();
    $project = $this->get(TranslationCenterPage::getUrl(['locale' => 'bg']))->assertOk()->getContent();
    $count = number_format(app(SiteTextCatalog::class)->count());

    foreach ([$sites, $project] as $html) {
        expect($html)
            ->toContain('href="'.e(TranslationCenterPage::getUrl(['locale' => 'bg'])).'"')
            ->toContain('href="'.e(SiteTextsPage::getUrl(['locale' => 'bg'])).'"')
            ->toContain('<span class="rg-admin-tab__count">'.$count.'</span>');
    }

    expect($sites)->toMatch('#<a href="[^"]*site-texts\?locale=bg"[^>]*aria-current="page"#')
        ->and($project)->toMatch('#<a href="[^"]*translation-center\?locale=bg"[^>]*aria-current="page"#');
});

it('lists every line each language translates, in the catalogs\' order, and none only English reads', function () {
    $keys = siteTextKeys(siteTexts('bg'));

    expect($keys)->not->toBeEmpty()
        ->and($keys)->toBe(array_map(fn (SiteText $text): string => $text->key, app(SiteTextCatalog::class)->texts('bg')))
        ->and(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'admin.')))->toBe([]);
});

it('sends every line once, as data the browser draws a page of rows from, and draws no row itself', function () {
    $html = $this->get(SiteTextsPage::getUrl(['locale' => 'bg']))->assertOk()->getContent();
    $sent = siteTextLinesSent($html);

    expect(array_column($sent, 'key'))->toBe(array_map(fn (SiteText $text): string => $text->key, app(SiteTextCatalog::class)->texts('bg')))
        // The row is a template, drawn by the browser for the page on screen; none is drawn here.
        ->and(livewireDom($html)->query("//*[@role='table']//*[@role='row'][@data-key]")->length)->toBe(0)
        ->and(livewireDom($html)->query("//*[@role='table']/template[@x-for='text in pageTexts']")->length)->toBe(1)
        // The text itself, never its markup: the browser escapes it and marks its placeholders.
        ->and(array_keys(siteTextLine(siteTexts('bg'), 'ui.nav.hot')['english'][0]))->toBe(['name', 'text'])
        ->and(SiteTextsPage::PER_PAGE)->toBe(25);
});

it('shows a line as the language\'s visitors read it, beside the English it translates', function () {
    $line = siteTextLine($page = siteTexts('bg'), 'mail.verify.subject');

    expect(siteTextForms($line, 'english'))->toBe([trans('mail.verify.subject', [], 'en')])
        ->and(siteTextForms($line, 'translation'))->toBe([trans('mail.verify.subject', [], 'bg')])
        ->and($line['english'][0]['name'])->toBeNull()
        ->and($page->viewData('client')['areaLabels'][$line['area']])->toBe('Emails');
});

it('shows a line with a number form by form, each named by the numbers that choose it', function () {
    $line = siteTextLine(siteTexts('uk'), 'ui.voting.votes_count');

    expect($line['plural'])->toBeTrue()
        // English: one, then every other number.
        ->and(array_column($line['english'], 'name'))->toBe(['1', '0, 2, 3…'])
        // Ukrainian: three forms.
        ->and(array_column($line['translation'], 'name'))->toBe(['1, 21, 31…', '2, 3, 4…', '0, 5, 6…']);
});

it('writes a right-to-left language right to left, keeping each placeholder whole', function () {
    $rtl = rightToLeftLocales()[0];
    $page = siteTexts($rtl);
    $template = (string) livewireFragment($page, "//*[@role='table']/template[@x-for='text in pageTexts']");

    // The language's text, and the text it was checked on, are written its way; each placeholder is a chip.
    expect($template)
        ->toContain("lang=\"{$rtl}\" dir=\"rtl\" x-html=\"marked(text.translation[0].text)\"")
        ->toContain("lang=\"{$rtl}\" dir=\"rtl\" x-html=\"marked(text.checked[0].text)\"")
        ->toContain('lang="en" dir="ltr" x-html="marked(text.english[0].text)"')
        ->and(siteTextLine($page, 'auth.throttle')['placeholders'])->toBe([':seconds']);
});

it('escapes a line before marking its placeholders', function () {
    expect(SiteTextsPage::marked('<b>:count</b> & "more"'))
        ->toBe('&lt;b&gt;<bdi dir="ltr" class="rg-admin-site-text__placeholder">:count</bdi>&lt;/b&gt; &amp; &quot;more&quot;');
});

it('counts the language\'s lines, their checks, and those left as the English', function () {
    $texts = app(SiteTextCatalog::class)->texts('bg');
    $checked = $texts[0];
    $changed = $texts[1];
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => $checked->key, 'english' => $checked->english, 'translation' => (string) $checked->translation, 'reviewed_at' => now()]);
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => $changed->key, 'english' => 'Older English', 'translation' => (string) $changed->translation, 'reviewed_at' => now()]);

    $stats = [];
    $xpath = livewireDom(siteTexts('bg'));

    foreach ($xpath->query('//dl[contains(@class, "rg-admin-stats")]/div') as $stat) {
        $stats[trim((string) $xpath->query('.//dt', $stat)->item(0)?->textContent)] = trim((string) $xpath->query('.//dd', $stat)->item(0)?->textContent);
    }

    expect($stats)->toBe([
        'Site texts' => number_format(count($texts)),
        'Reviewed' => '1',
        'Not reviewed' => number_format(count($texts) - 2),
        'Changed since review' => '1',
        'Same as English' => number_format(count(array_filter($texts, fn (SiteText $text): bool => $text->isSameAsEnglish()))),
    ]);
});

it('marks a line right as the row showed it, and says who checked it and when', function () {
    $this->actingAs($translator = User::factory()->translator()->create(['name' => 'Мария']));
    Carbon::setTestNow('2026-12-15 10:00:00');
    $text = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg');
    $page = siteTexts('bg');

    expect(siteTextLine($page, 'ui.nav.hot'))->toMatchArray(['state' => 'unreviewed', 'note' => 'Nobody has checked it yet']);

    $page->call('markReviewed', 'ui.nav.hot', 'bg', $text->fingerprint())
        ->assertReturned(['reviewed' => true, 'review' => ['state' => 'reviewed', 'stamp' => SiteTextReview::query()->sole()->stamp(), 'by' => 'Мария', 'when' => '15 Dec 2026', 'note' => 'Checked by Мария · 15 Dec 2026']]);

    expect(SiteTextReview::query()->where('key', 'ui.nav.hot')->value('reviewed_by'))->toBe($translator->id)
        ->and(siteTextLine(siteTexts('bg'), 'ui.nav.hot'))->toMatchArray(['state' => 'reviewed', 'note' => 'Checked by Мария · 15 Dec 2026']);

    siteTexts('bg')->call('context', 'ui.nav.hot', 'bg')->assertReturned(fn (array $context): bool => $context['review']['state'] === 'reviewed'
        && $context['review']['note'] === 'Checked by Мария · 15 Dec 2026');
});

it('refuses a check the action refuses, saying why, and records nothing', function () {
    $page = siteTexts('bg');

    $page->call('markReviewed', 'ui.nav.hot', 'bg', 'stale')->assertReturned(fn (array $answer): bool => $answer['reviewed'] === false
        && str_starts_with($answer['error'], 'A release changed this text'));

    auth()->user()->update(['role' => UserRole::Moderator]);

    $page->call('markReviewed', 'ui.nav.hot', 'bg', app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint())->assertForbidden();

    expect(SiteTextReview::query()->count())->toBe(0);
});

it('shows what a release changed since a line was checked: the English sentence by sentence, the language\'s text as it was', function () {
    $text = app(SiteTextCatalog::class)->find('mail.verify.subject', 'bg');
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => $text->key, 'english' => 'Confirm the address', 'translation' => 'Потвърдете адреса', 'reviewed_by' => User::factory()->create(['name' => 'Мария'])->id, 'reviewed_at' => '2026-12-09 12:00:00']);

    $line = siteTextLine(siteTexts('bg'), 'mail.verify.subject');

    expect($line)->toMatchArray(['state' => 'changed', 'note' => 'The English and this text changed since Мария checked it'])
        // The English sentence by sentence, drawn as Project content draws it.
        ->and($line['change'])->toContain('<del><span class="rg-admin-sr-only">Removed: </span>the</del><ins><span class="rg-admin-sr-only">Added: </span>your email</ins>')
        // The language's text as it was checked.
        ->and(siteTextForms($line, 'checked'))->toBe(['Потвърдете адреса']);
});

it('says what changed since a check: the English, the language\'s text, or both', function () {
    $hot = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg');
    $reviewer = User::factory()->create(['name' => 'Мария'])->id;
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => 'ui.nav.hot', 'english' => 'Older', 'translation' => (string) $hot->translation, 'reviewed_by' => $reviewer, 'reviewed_at' => now()]);
    $subject = app(SiteTextCatalog::class)->find('mail.verify.subject', 'bg');
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => 'mail.verify.subject', 'english' => $subject->english, 'translation' => 'По-старо', 'reviewed_by' => $reviewer, 'reviewed_at' => now()]);

    $page = siteTexts('bg');

    expect(siteTextLine($page, 'ui.nav.hot'))->toMatchArray(['note' => 'The English changed since Мария checked it', 'checked' => null])
        ->and(siteTextLine($page, 'ui.nav.hot')['change'])->not->toBeNull()
        ->and(siteTextLine($page, 'mail.verify.subject'))->toMatchArray(['note' => 'This text changed since Мария checked it', 'change' => null])
        ->and(siteTextForms(siteTextLine($page, 'mail.verify.subject'), 'checked'))->toBe(['По-старо']);
});

it('escapes who checked a line, and the text it was checked on', function () {
    $hot = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg');
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => 'ui.nav.hot', 'english' => $hot->english, 'translation' => '<script>alert(1)</script>', 'reviewed_by' => User::factory()->create(['name' => '<b>Мария</b>'])->id, 'reviewed_at' => now()]);

    $html = siteTexts('bg')->html();
    $line = collect(siteTextLinesSent($html))->firstWhere('key', 'ui.nav.hot');

    // Sent as text, which the browser writes as text: never as markup inside the page.
    expect($html)->not->toContain('<script>alert(1)</script>')->not->toContain('<b>Мария</b>')
        ->and($html)->toContain('\u003Cscript\u003Ealert(1)\u003C/script\u003E')->toContain('\u003Cb\u003EМария\u003C/b\u003E')
        ->and($line['by'])->toBe('<b>Мария</b>')
        ->and(siteTextForms($line, 'checked'))->toBe(['<script>alert(1)</script>']);
});

it('opens on the filter the URL names, for the browser to apply it before it draws a row', function () {
    $page = siteTexts('bg', ['mode' => 'changed']);

    expect($page->viewData('filters')['mode'])->toBe('changed')
        ->and(livewireDom($page)->query("//*[@role='table']//*[@role='row'][@data-key]")->length)->toBe(0)
        ->and(siteTexts('bg', ['mode' => 'nonsense'])->viewData('filters')['mode'])->toBe('all');
});

it('keeps every line\'s key short enough for the checks and suggestions kept of it', function () {
    expect(array_filter(app(SiteTextCatalog::class)->texts('en'), fn (SiteText $text): bool => strlen($text->key) > 191))->toBe([]);
});

it('opens on the language the URL names, disabled or not, and on the default for anything else', function (mixed $locale) {
    expect(siteTexts($locale)->get('locale'))->toBe(TranslationCenterPage::target($locale));
})->with([['bg'], ['en'], ['xx'], [['bg']], [null]]);

it('names every catalog a language translates, so no area reads as a bare file name', function () {
    expect(array_diff(app(SiteTextCatalog::class)->catalogs(), array_keys(SiteTextCatalog::AREAS)))->toBe([]);
});

it('reads one line\'s context when the drawer opens: where the code names it, its forms and every other language', function () {
    $targets = TranslationCenterPage::targets();
    $rtl = rightToLeftLocales()[0];

    siteTexts('bg')
        ->call('context', 'mail.verify.action', 'bg')
        ->assertReturned(function (array $context) use ($targets, $rtl): bool {
            $others = array_column($context['others'], 'dir', 'code');

            return $context['key'] === 'mail.verify.action'
                && $context['area'] === 'Emails'
                && $context['usages'] !== []
                && collect($context['usages'])->every(fn (string $file): bool => str_contains((string) file_get_contents(base_path($file)), "'mail.verify.action'") || str_contains((string) file_get_contents(base_path($file)), '"mail.verify.action"'))
                // The reader of the code and the deploy's caches are not where a line appears.
                && ! in_array('app/Support/Translations/SiteTextUsages.php', $context['usages'], true)
                && collect($context['usages'])->every(fn (string $file): bool => ! str_starts_with($file, 'bootstrap/'))
                && $context['usageNote'] === null
                && $context['english'][0]['text'] === trans('mail.verify.action', [], 'en')
                && $context['translation'][0]['text'] === trans('mail.verify.action', [], 'bg')
                && $context['targetCode'] === 'bg'
                && $context['plural'] === false
                && count($context['others']) === count($targets) - 1
                && ! isset($others['bg']) && ! isset($others['en'])
                && $others[$rtl] === 'rtl';
        });
});

it('says why no file names a line that Laravel reads itself', function () {
    siteTexts('bg')
        ->call('context', 'validation.required', 'bg')
        ->assertReturned(fn (array $context): bool => $context['usages'] === []
            && $context['usageNote'] === 'Laravel reads this line itself, so no file of the site names it.'
            && $context['area'] === 'Form errors');
});

it('gives a line with a number its forms and how many the language needs', function () {
    siteTexts('uk')
        ->call('context', 'ui.voting.votes_count', 'uk')
        ->assertReturned(fn (array $context): bool => $context['plural'] === true
            && array_column($context['english'], 'name') === ['1', '0, 2, 3…']
            && array_column($context['translation'], 'name') === ['1, 21, 31…', '2, 3, 4…', '0, 5, 6…']
            && $context['formCounts'] === 'English 2 · Ukrainian 3 of 3'
            && $context['placeholders'] === [':count']);
});

it('shows a line a language lacks as missing, its visitors reading the English, in the row, the figures and the drawer', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New'], 'votes' => ':count vote|:count votes']],
        'bg' => ['ui' => ['nav' => ['hot' => 'Популярни']]],
    ]));

    $page = siteTexts('bg');

    expect(siteTextLine($page, 'ui.nav.new'))->toMatchArray(['missing' => true, 'translation' => [], 'state' => 'missing', 'note' => 'Visitors read the English text'])
        ->and(siteTextLine($page, 'ui.nav.hot')['missing'])->toBeFalse()
        ->and(livewireFragment($page, '//dl[contains(@class, "rg-admin-stats")]'))->toContain('<dt class="rg-admin-stat__label">Missing</dt><dd class="rg-admin-stat__value">2</dd>');

    $page->call('context', 'ui.votes', 'bg')->assertReturned(fn (array $context): bool => $context['missing'] === true
        && $context['translation'] === []
        && $context['formCounts'] === 'English 2 · Bulgarian missing');
});

it('escapes every line, in the row and in the drawer, whatever a release puts in it', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => '<img src=x onerror=alert(1)> :count']]],
        'bg' => ['ui' => ['nav' => ['hot' => '<script>alert(1)</script> :count']]],
    ]));

    $page = siteTexts('bg');

    // The row's text goes as text, escaped and marked by the browser: AdminSiteTextsBrowserTest's "draws a line
    // holding markup as text" draws such a line and finds nothing of it turned into an element.
    expect($page->html())->not->toContain('<script>alert(1)</script>')->not->toContain('<img src=x')
        ->and(siteTextForms(collect(siteTextLinesSent($page->html()))->firstWhere('key', 'ui.nav.hot'), 'translation'))->toBe(['<script>alert(1)</script> :count']);

    $page->call('context', 'ui.nav.hot', 'bg')->assertReturned(fn (array $context): bool => $context['translation'][0]['html'] === '&lt;script&gt;alert(1)&lt;/script&gt; <bdi dir="ltr" class="rg-admin-site-text__placeholder">:count</bdi>'
        && $context['english'][0]['html'] === '&lt;img src=x onerror=alert(1)&gt; <bdi dir="ltr" class="rg-admin-site-text__placeholder">:count</bdi>');
});

it('names a line with a number even when the language writes it in one form, in the row and in the drawer', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot'], 'votes' => ':count vote|:count votes']],
        'bg' => ['ui' => ['nav' => ['hot' => 'Популярни'], 'votes' => 'Гласове: :count']],
    ]));

    $page = siteTexts('bg');

    expect(siteTextLine($page, 'ui.votes')['translation'])->toBe([['name' => 'Any number', 'text' => 'Гласове: :count']])
        // A line without a number stays one unnamed box.
        ->and(array_column(siteTextLine($page, 'ui.nav.hot')['translation'], 'name'))->toBe([null]);

    $page->call('context', 'ui.votes', 'bg')->assertReturned(fn (array $context): bool => $context['translation'][0]['name'] === 'Any number'
        && $context['english'][1]['name'] === '0, 2, 3…');
});

it('isolates the placeholders of every other language in the drawer, escaped first', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['wait' => 'Wait :seconds seconds']],
        'bg' => ['ui' => ['wait' => 'Изчакайте :seconds секунди']],
        'ar' => ['ui' => ['wait' => '<b>انتظر</b> :seconds ثانية']],
    ]));

    siteTexts('bg')->call('context', 'ui.wait', 'bg')->assertReturned(function (array $context): bool {
        $arabic = collect($context['others'])->firstWhere('code', 'ar');

        return $arabic['html'] === '&lt;b&gt;انتظر&lt;/b&gt; <bdi dir="ltr" class="rg-admin-site-text__placeholder">:seconds</bdi> ثانية'
            && ! array_key_exists('text', $arabic);
    });
});

it('counts the project\'s items for its tab as the first list does', function () {
    Category::factory()->create(['slug' => 'dogs', 'name' => 'Dogs', 'is_active' => true]);

    $count = fn (string $html): array => array_map(
        fn (DOMElement $tab): string => trim((string) $tab->textContent),
        iterator_to_array(livewireDom($html)->query('//*[contains(@class, "rg-admin-tab__count")]')),
    );

    expect($count($this->get(SiteTextsPage::getUrl(['locale' => 'bg']))->getContent()))
        ->toBe($count($this->get(TranslationCenterPage::getUrl(['locale' => 'bg']))->getContent()));
});

it('draws a line\'s email when the drawer asks for it, and only for mail text', function () {
    siteTexts('bg')->call('context', 'mail.verify.action', 'bg')->assertReturned(fn (array $context): bool => $context['mail'] === true);
    siteTexts('bg')->call('context', 'ui.nav.hot', 'bg')->assertReturned(fn (array $context): bool => $context['mail'] === false);

    siteTexts('bg')->call('mailPreview', 'mail.verify.action', 'bg')->assertReturned(fn (array $mail): bool => $mail['marked'] === true
        && str_contains($mail['html'], '<mark class="rg-mail-preview-mark">'));

    foreach ([['ui.nav.hot', 'bg'], ['mail.verify.action', 'en'], ['mail.verify.action', 'xx'], ['nothing', 'bg'], [['mail.verify.action'], 'bg']] as [$key, $locale]) {
        siteTexts('bg')->call('mailPreview', $key, $locale)->assertReturned(null);
    }
});

it('answers nothing for a key or a language it does not have, whatever is sent', function (mixed $key, mixed $locale) {
    siteTexts('bg')->call('context', $key, $locale)->assertReturned(null);
})->with([
    'an unknown key' => ['ui.nope.nothing', 'bg'],
    'a catalog only English reads' => ['admin.project_settings.title', 'bg'],
    'a whole group, not a line' => ['ui.nav', 'bg'],
    'not a key' => [['ui.nav.hot'], 'bg'],
    'English, the reference' => ['ui.nav.hot', 'en'],
    'an unknown language' => ['ui.nav.hot', 'xx'],
    'no language' => ['ui.nav.hot', null],
]);

it('offers to send a line back only once it is checked, and sends it back to be checked again', function () {
    $this->actingAs(User::factory()->translator()->create(['name' => 'Мария']));
    $text = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg');
    // The row's Review again shows only for a checked line, Looks right for any other.
    $template = (string) livewireFragment(siteTexts('bg'), "//*[@role='table']/template[@x-for='text in pageTexts']");

    expect($template)->toMatch('/rg-admin-site-text__review-again"\s+x-show="text.state === \'reviewed\'"/')
        ->toMatch('/rg-admin-site-text__looks-right"\s+x-show="text.state !== \'reviewed\'"/')
        ->and(siteTextLine(siteTexts('bg'), 'ui.nav.hot')['state'])->toBe('unreviewed');

    siteTexts('bg')->call('markReviewed', 'ui.nav.hot', 'bg', $text->fingerprint());

    expect(SiteTextsPage::MODES)->toContain('reviewed')
        ->and(siteTextLine(siteTexts('bg'), 'ui.nav.hot')['state'])->toBe('reviewed');

    siteTexts('bg')->call('reviewAgain', 'ui.nav.hot', 'bg', $text->fingerprint(), SiteTextReview::query()->sole()->stamp())
        ->assertReturned(['reopened' => true, 'review' => ['state' => 'unreviewed', 'stamp' => null, 'by' => null, 'when' => null, 'note' => 'Nobody has checked it yet']]);

    expect(SiteTextReview::query()->count())->toBe(0)
        ->and(siteTextLine(siteTexts('bg'), 'ui.nav.hot')['state'])->toBe('unreviewed');
});

it('refuses to send a line back for anyone who does not translate, for a line or language it does not know, or over a text the page no longer shows', function () {
    $this->actingAs(User::factory()->translator()->create());
    $fingerprint = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint();
    siteTexts('bg')->call('markReviewed', 'ui.nav.hot', 'bg', $fingerprint);

    $stamp = SiteTextReview::query()->sole()->stamp();

    siteTexts('bg')->call('reviewAgain', 'ui.nav.nowhere', 'bg', $fingerprint, $stamp)->assertReturned(fn (array $answer): bool => $answer['reopened'] === false);
    siteTexts('bg')->call('reviewAgain', 'ui.nav.hot', 'en', $fingerprint, $stamp)->assertReturned(fn (array $answer): bool => $answer['reopened'] === false);
    // A release changed the line since the page drew it: a check made since is never taken back unseen.
    siteTexts('bg')->call('reviewAgain', 'ui.nav.hot', 'bg', 'stale', $stamp)->assertReturned(fn (array $answer): bool => $answer['reopened'] === false
        && str_starts_with($answer['error'], 'A release changed this text'));

    expect(fn () => app(ReopenSiteTextReviewAction::class)->handle(User::factory()->moderator()->create(), 'ui.nav.hot', 'bg', $fingerprint, $stamp))->toThrow(CannotReviewSiteTextException::class)
        ->and(SiteTextReview::query()->count())->toBe(1);
});

it('takes back only the check the page showed, never one made again since on the same text', function () {
    $this->actingAs(User::factory()->translator()->create(['name' => 'Мария']));
    $fingerprint = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint();
    Carbon::setTestNow('2026-12-19 10:00:00');
    siteTexts('bg')->call('markReviewed', 'ui.nav.hot', 'bg', $fingerprint);
    $shown = SiteTextReview::query()->sole()->stamp();

    // Another translator checks the same text again meanwhile.
    Carbon::setTestNow('2026-12-19 10:05:00');
    app(MarkSiteTextReviewedAction::class)->handle($other = User::factory()->translator()->create(), 'ui.nav.hot', 'bg', $fingerprint);

    siteTexts('bg')->call('reviewAgain', 'ui.nav.hot', 'bg', $fingerprint, $shown)->assertReturned(fn (array $answer): bool => $answer['reopened'] === false
        && str_starts_with($answer['error'], 'Someone checked this text again'));

    expect(SiteTextReview::query()->sole()->reviewed_by)->toBe($other->id);
});

it('tells apart two checks the same translator made within one second', function () {
    $this->actingAs($translator = User::factory()->translator()->create());
    $fingerprint = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint();
    Carbon::setTestNow('2026-12-19 10:00:00');
    siteTexts('bg')->call('markReviewed', 'ui.nav.hot', 'bg', $fingerprint);
    $shown = SiteTextReview::query()->sole()->stamp();

    // The same translator checks it again, in another tab, within the same second.
    app(MarkSiteTextReviewedAction::class)->handle($translator, 'ui.nav.hot', 'bg', $fingerprint);
    $again = SiteTextReview::query()->sole();

    expect($again->stamp())->not->toBe($shown);

    siteTexts('bg')->call('reviewAgain', 'ui.nav.hot', 'bg', $fingerprint, $shown)->assertReturned(fn (array $answer): bool => $answer['reopened'] === false
        && str_starts_with($answer['error'], 'Someone checked this text again'));

    expect(SiteTextReview::query()->sole()->check_id)->toBe($again->check_id);
});
