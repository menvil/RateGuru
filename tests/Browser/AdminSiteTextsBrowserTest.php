<?php

use App\Actions\Translations\DecideSiteTextSuggestionAction;
use App\Actions\Translations\MarkSiteTextReviewedAction;
use App\Actions\Translations\ReopenSiteTextReviewAction;
use App\Filament\Pages\SiteTextsPage;
use App\Models\ProjectSettings;
use App\Models\SiteTextNote;
use App\Models\SiteTextReview;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Str;

/*
 * Translation Center's site texts in a real browser: the Admin v2 layout at
 * each width, the tabs between its two lists, the filters that never ask the
 * server, the page of rows drawn from every line, a link to one line, the
 * context drawer with every other language, and a language read right to
 * left — measured from the page the browser built.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
});

afterEach(fn () => removeCatalogScratchDirectory($this));

/** What the site texts screen shows right now. */
function siteTextsScreen(mixed $page): array
{
    return $page->script(<<<'JS'
        (() => {
            const visible = (el) => !! el && getComputedStyle(el).display !== 'none' && el.getBoundingClientRect().width > 0

            return {
                rows: [...document.querySelectorAll('[role="table"] [role="row"][data-key]')].filter((row) => visible(row)).map((row) => row.dataset.key),
                count: document.querySelector('.rg-admin-toolbar__count')?.textContent.trim() ?? null,
                search: location.search,
                drawer: visible(document.querySelector('.rg-admin-drawer')),
                overflow: document.documentElement.scrollWidth > window.innerWidth,
            }
        })()
    JS);
}

/** @return list<string> every line of a language, in the list's order */
function siteTextKeysOf(string $locale): array
{
    return array_map(fn (SiteText $text): string => $text->key, app(SiteTextCatalog::class)->texts($locale));
}

/** The page of the whole list that holds a line. */
function siteTextPageOf(string $key, string $locale): int
{
    return intdiv((int) array_search($key, siteTextKeysOf($locale), true), SiteTextsPage::PER_PAGE) + 1;
}

it('draws the site texts in Admin v2, Translation Center still current, its tabs linking the two lists', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);

    expect($page->script(<<<'JS'
        (() => ({
            active: document.querySelector('#rg-admin-sidebar a[aria-current="page"] .rg-admin-nav-item__label')?.textContent.trim(),
            tabs: [...document.querySelectorAll('.rg-admin-tabs .rg-admin-tab')].map((tab) => [tab.firstChild.textContent.trim(), tab.getAttribute('aria-current')]),
            columns: getComputedStyle(document.querySelector('.rg-admin-translation-row:not(.rg-admin-translation-row--head)')).gridTemplateColumns.split(' ').length,
            filament: document.querySelectorAll('.fi-ta, .fi-ta-ctn, .fi-section, .fi-header-heading, .fi-modal').length,
            fields: document.querySelectorAll('[role="table"] input, [role="table"] textarea').length,
        }))()
    JS))->toMatchArray([
        'active' => 'Translation Center',
        'tabs' => [['Project content', null], ['Site texts', 'page']],
        'columns' => 3,
        'filament' => 0,
        'fields' => 0,
    ]);

    expect(siteTextsScreen($page))->toMatchArray([
        'count' => number_format(app(SiteTextCatalog::class)->count()).' of '.number_format(app(SiteTextCatalog::class)->count()).' texts',
        'overflow' => false,
    ]);

    $page->assertNoJavaScriptErrors();
});

it('keeps the text, the English and the language in that order at every width, without the page scrolling sideways', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'uk', 'q' => 'votes_count'], false), 1440, 900);

    foreach (['wide' => [1440, 3], 'rail' => [1024, 3], 'phone' => [390, 1]] as [$width, $columns]) {
        resizeAndSettle($page, $width, 900);

        expect($page->script(<<<'JS'
            (() => ({
                columns: getComputedStyle(document.querySelector('[data-key="ui.voting.votes_count"]')).gridTemplateColumns.split(' ').length,
                overflow: document.documentElement.scrollWidth > window.innerWidth,
                forms: [...document.querySelectorAll('[data-key="ui.voting.votes_count"] .rg-admin-site-text__form')].every((form) => form.getBoundingClientRect().width > 0),
            }))()
        JS))->toBe(['columns' => $columns, 'overflow' => false, 'forms' => true]);
    }
});

it('filters in the browser, by search and by area, keeping both in the URL and asking the server nothing', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);

    $page->script('window.rgRequests = 0; Livewire.hook("request", () => { window.rgRequests++ })');
    $page->type('#rg-admin-site-texts-search', 'votes_count');

    waitForScript($page, "document.querySelector('.rg-admin-toolbar__count').textContent.trim().startsWith('1 of')", true);

    expect(siteTextsScreen($page))->toMatchArray(['rows' => ['ui.voting.votes_count'], 'search' => '?locale=bg&q=votes_count'])
        ->and($page->script('window.rgRequests'))->toBe(0);

    $page->script("document.querySelector('[x-data*=\"rgAdminSiteTexts\"]')._x_dataStack[0].query = ''");
    $page->script("document.querySelector('[x-data*=\"rgAdminSiteTexts\"]')._x_dataStack[0].area = 'mail'");

    waitForScript($page, 'location.search', '?locale=bg&area=mail');
    // The rows are drawn again after the URL is written: wait for them, not for the URL.
    waitForScript($page, "[...document.querySelectorAll('[role=\"table\"] [role=\"row\"][data-key]')].filter((row) => getComputedStyle(row).display !== 'none').every((row) => row.dataset.key.startsWith('mail.'))", true);

    $rows = siteTextsScreen($page)['rows'];

    expect($rows)->not->toBeEmpty()
        ->and(array_filter($rows, fn (string $key): bool => ! str_starts_with($key, 'mail.')))->toBe([])
        ->and($page->script('window.rgRequests'))->toBe(0);
});

it('follows a link to one line, loosening the filters that would hide it', function () {
    $page = visit(SiteTextsPage::getUrl(['locale' => 'bg', 'area' => 'mail', 'key' => 'ui.nav.hot'], false))->resize(1440, 900);
    $on = siteTextPageOf('ui.nav.hot', 'bg');

    // The line is marked for a moment only (4 s), so it is looked for as soon as the page is there, not after
    // its fonts, which a busy machine can take longer than that to load.
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"]')?.classList.contains('rg-admin-translation-row--linked') === true", true, 3.0);

    waitForTranslationCenter($page);

    // On the page that holds it, which the URL keeps in place of the link.
    expect(siteTextsScreen($page)['search'])->toBe($on === 1 ? '?locale=bg' : "?locale=bg&page={$on}")
        ->and($page->script("document.activeElement.closest('[data-key]')?.dataset.key"))->toBe('ui.nav.hot');
});

it('opens a line\'s context with where it appears and every other language, searched in the drawer, each read its own way', function () {
    $rtl = rightToLeftLocales()[0];
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'q' => 'mail.verify.action'], false), 1440, 900);

    $page->click('[data-key="mail.verify.action"] .rg-admin-translation-row__context');

    waitForScript($page, "document.querySelectorAll('.rg-admin-drawer .rg-admin-translation-context__other').length > 0", true);

    $drawer = fn (): array => $page->script(sprintf(<<<'JS'
        (() => ({
            usages: [...document.querySelectorAll('.rg-admin-drawer .rg-admin-site-text__usages li')].map((li) => li.textContent.trim()),
            others: [...document.querySelectorAll('.rg-admin-drawer .rg-admin-translation-context__other-translation')].map((other) => other.getAttribute('lang')),
            rtl: document.querySelector('.rg-admin-drawer .rg-admin-translation-context__other-translation[lang="%s"]')?.getAttribute('dir') ?? null,
        }))()
    JS, $rtl));

    $opened = $drawer();

    expect($opened['usages'])->not->toBeEmpty()
        ->and($opened['others'])->not->toContain('bg')->not->toContain('en')
        ->and(count($opened['others']))->toBe(count(translatedLocales()) - 1)
        ->and($opened['rtl'])->toBe('rtl');

    $page->type('#rg-admin-site-texts-others-search', 'ukr');

    waitForScript($page, "document.querySelectorAll('.rg-admin-drawer .rg-admin-translation-context__other').length === 1", true);

    expect($drawer()['others'])->toBe(['uk'])
        ->and(siteTextsScreen($page)['drawer'])->toBeTrue();

    $page->assertNoJavaScriptErrors();
});

it('writes a right-to-left language right to left, each placeholder whole, inside a left-to-right screen', function () {
    // A line of one form, in English and in every right-to-left language: its text is one box, written in the
    // language's direction (a line with a number draws each of its forms in a box of its own).
    $rtl = rightToLeftLocales()[0];
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => $rtl, 'q' => 'games.duel.challenge_title'], false), 1440, 900);

    expect($page->script(<<<'JS'
        (() => {
            const text = document.querySelector('[data-key="games.duel.challenge_title"] [role="cell"]:last-child .rg-admin-translation-row__source')
            const placeholder = text.querySelector('.rg-admin-site-text__placeholder')

            return {
                screen: getComputedStyle(document.querySelector('.rg-admin-translation-center')).direction,
                text: getComputedStyle(text).direction,
                placeholder: placeholder.textContent,
                isolated: getComputedStyle(placeholder).unicodeBidi,
            }
        })()
    JS))->toBe(['screen' => 'ltr', 'text' => 'rtl', 'placeholder' => ':rival', 'isolated' => 'isolate']);
});

it('drops the answer to a drawer opening that comes after the drawer was closed', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'q' => 'nav.hot'], false), 1440, 900);

    // The answer is held back until the drawer has been opened and closed again.
    $page->script(<<<'JS'
        (() => {
            // The screen's whole scope, as its own methods see it.
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            let release
            const held = new Promise((resolve) => release = resolve)

            data.server = () => ({ context: (key, locale) => held.then(() => wire.context(key, locale)) })
            data.openContext('ui.nav.hot').then(() => window.rgAnswered = true)
            data.closeContext()
            release()
        })()
    JS);

    waitForScript($page, 'window.rgAnswered === true', true);

    expect($page->script("document.querySelector('[x-data*=\"rgAdminSiteTexts\"]')._x_dataStack[0].context"))->toBeNull();

    $page->assertNoJavaScriptErrors();
});

it('marks a line right in its row, counting it at once, and lets it leave Not reviewed for the next one', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'mode' => 'unreviewed', 'key' => 'ui.nav.hot'], false), 1440, 900);
    $total = app(SiteTextCatalog::class)->count();
    $on = siteTextPageOf('ui.nav.hot', 'bg');

    $figures = fn (): array => $page->script("[...document.querySelectorAll('.rg-admin-stats .rg-admin-stat')].map((stat) => stat.innerText.replace(/\\s+/g, ' ').trim())");

    expect($figures())->toContain('REVIEWED 0', 'NOT REVIEWED '.number_format($total))
        ->and(siteTextsScreen($page)['rows'])->toContain('ui.nav.hot');

    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__looks-right');

    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"]') === null", true);

    // Focus went on to the next line still to check, not to the page.
    waitForScript($page, "document.activeElement?.classList.contains('rg-admin-site-text__looks-right') && document.activeElement.closest('[data-key]').dataset.key !== 'ui.nav.hot'", true);

    expect($figures())->toContain('REVIEWED 1', 'NOT REVIEWED '.number_format($total - 1))
        ->and(siteTextsScreen($page))->toMatchArray(['search' => $on === 1 ? '?locale=bg&mode=unreviewed' : "?locale=bg&mode=unreviewed&page={$on}"])
        ->and(SiteTextReview::query()->where('locale', 'bg')->where('key', 'ui.nav.hot')->exists())->toBeTrue();

    // Shown again under All, on its page, as checked, with who checked it.
    $page->script("(() => { const data = Alpine.\$data(document.querySelector('[x-data*=\"rgAdminSiteTexts\"]')); data.mode = 'all'; data.reveal('ui.nav.hot') })()");

    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-translation-row__note').textContent.startsWith('Checked by')", true);

    $page->assertNoJavaScriptErrors();
});

it('draws a line\'s email in the drawer, isolated from the panel, the line marked', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'area' => 'mail', 'q' => 'mail.verify.action'], false), 1440, 900);

    $page->click('[data-key="mail.verify.action"] .rg-admin-translation-row__context');
    waitForScript($page, "!! document.querySelector('.rg-admin-drawer .rg-admin-site-text__mail-load')", true);
    $page->click('.rg-admin-drawer .rg-admin-site-text__mail-load');

    waitForScript($page, "!! document.querySelector('.rg-admin-site-text__mail-frame')", true);

    expect($page->script(<<<'JS'
        (() => {
            const frame = document.querySelector('.rg-admin-site-text__mail-frame')

            return {
                sandbox: frame.getAttribute('sandbox'),
                marked: frame.getAttribute('srcdoc').includes('<mark class="rg-mail-preview-mark">'),
                subject: document.querySelector('.rg-admin-site-text__mail-subject bdi').textContent.length > 0,
            }
        })()
    JS))->toBe(['sandbox' => '', 'marked' => true, 'subject' => true]);

    $page->assertNoJavaScriptErrors();
});

it('lets a translator suggest a change in a line\'s row, form by form, see it there and withdraw it', function () {
    $this->actingAs(User::factory()->translator()->create());
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'uk', 'q' => 'votes_count'], false), 1440, 900);

    $page->click('[data-key="ui.voting.votes_count"] .rg-admin-site-text__suggest');
    waitForScript($page, "document.querySelectorAll('[data-key=\"ui.voting.votes_count\"] .rg-admin-site-text__editor textarea').length", 4);

    // Three forms, each named, already holding the text the row shows; focus in the first, once the form is drawn.
    waitForScript($page, 'document.activeElement.value', ':count голос');

    expect($page->script("[...document.querySelectorAll('[data-key=\"ui.voting.votes_count\"] .rg-admin-site-text__editor label span')].slice(0, 3).map((name) => name.textContent)"))->toBe(['1, 21, 31…', '2, 3, 4…', '0, 5, 6…']);

    $page->script("(() => { const field = document.querySelectorAll('[data-key=\"ui.voting.votes_count\"] .rg-admin-site-text__editor textarea')[2]; field.value = ':count голосів!'; field.dispatchEvent(new Event('input')) })()");
    $page->click('[data-key="ui.voting.votes_count"] .rg-admin-site-text__editor .rg-admin-button--primary');

    waitForScript($page, "document.querySelector('[data-key=\"ui.voting.votes_count\"] .rg-admin-site-text__mine-label')?.textContent", 'Your suggestion · waiting for an administrator');

    // The form gone, focus is back on what opened it, once that is shown again.
    waitForScript($page, 'document.activeElement.textContent.trim()', 'Suggest change: ui.voting.votes_count');

    expect(SiteTextSuggestion::query()->sole()->proposed)->toBe(':count голос|:count голоси|:count голосів!');

    $page->click('[data-key="ui.voting.votes_count"] .rg-admin-site-text__mine button');
    waitForScript($page, "document.querySelector('[data-key=\"ui.voting.votes_count\"] .rg-admin-site-text__mine') === null", true);

    // Its Withdraw gone with it, focus goes on to the row's Suggest change.
    waitForScript($page, 'document.activeElement.textContent.trim()', 'Suggest change: ui.voting.votes_count');

    expect(SiteTextSuggestion::query()->sole()->status->value)->toBe('withdrawn');

    $page->assertNoJavaScriptErrors();
});

it('puts an AI draft of a line in its form, marked as one, to send, ask for again or discard', function () {
    useScriptedTranslationProvider(answeringTranslationProvider([':count голос!', ':count голос?']));
    $this->actingAs(User::factory()->translator()->create());
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'uk', 'q' => 'votes_count'], false), 1440, 900);
    $row = '[data-key="ui.voting.votes_count"]';

    $page->click("{$row} .rg-admin-site-text__ai");
    waitForScript($page, "document.querySelectorAll('{$row} .rg-admin-site-text__editor textarea').length", 4);

    // The language's three forms, each the AI's, marked as a draft; focus in the first.
    waitForScript($page, 'document.activeElement.value', ':count голос!');

    expect($page->script("[...document.querySelectorAll('{$row} .rg-admin-site-text__editor textarea')].slice(0, 3).map((field) => field.value)"))->toBe([':count голос!', ':count голос!', ':count голос!'])
        ->and($page->script("document.querySelector('{$row} .rg-admin-site-text__ai-note').textContent"))->toStartWith('AI draft · scripted · scripted-model.');

    $page->script("[...document.querySelectorAll('{$row} .rg-admin-site-text__editor button')].find((button) => button.textContent.trim() === 'Regenerate').click()");
    waitForScript($page, "document.querySelector('{$row} .rg-admin-site-text__editor textarea').value", ':count голос?');

    $page->script("[...document.querySelectorAll('{$row} .rg-admin-site-text__editor button')].find((button) => button.textContent.trim() === 'Discard').click()");
    waitForScript($page, "document.querySelector('{$row} .rg-admin-site-text__editor') === null", true);

    // Nothing was sent, and focus is back on the button that asked, once it is shown again.
    waitForScript($page, 'document.activeElement.textContent.trim()', 'Suggest alternative: ui.voting.votes_count');

    expect(SiteTextSuggestion::query()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});

it('drops an AI draft that comes after its form was discarded, and opens no other line\'s form while one is on its way', function () {
    useScriptedTranslationProvider(answeringTranslationProvider([':count голос!']));
    $this->actingAs(User::factory()->translator()->create());
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'uk', 'q' => 'voting'], false), 1440, 900);

    // The answer is held back until the form has been opened, asked again and discarded.
    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            let release
            const held = new Promise((resolve) => release = resolve)

            data.startSuggest('ui.voting.votes_count', 'translation')
            data.editing.ai = { by: '', forms: [...data.editing.forms] }
            data.server = () => ({ aiDraft: (...args) => held.then(() => wire.aiDraft(...args)) })
            const asked = data.draftWithAi('ui.voting.votes_count')

            // Nothing else opens while it is on its way.
            window.rgOpened = (data.startSuggest('ui.voting.votes_title', 'translation'), data.editing.key)
            data.cancelSuggest()
            release()
            asked.then(() => window.rgAnswered = true)
        })()
    JS);

    waitForScript($page, 'window.rgAnswered === true', true);

    expect($page->script('window.rgOpened'))->toBe('ui.voting.votes_count')
        ->and($page->script('Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\')).editing'))->toBeNull()
        ->and($page->script("document.querySelector('.rg-admin-site-text__editor')"))->toBeNull();

    $page->assertNoJavaScriptErrors();
});

it('opens a translator\'s notices from the top bar above the whole screen, and hands focus back to the bell', function () {
    $translator = User::factory()->translator()->create();
    app(DecideSiteTextSuggestionAction::class)->reject(User::factory()->admin()->create(), suggestFor($translator, 'ui.nav.hot', 'bg', 'translation', 'Актуални')->id, 'One word is enough.');
    $this->actingAs($translator);
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);

    expect($page->script("document.querySelector('.rg-admin-translation-notices__bell').getAttribute('aria-label')"))->toBe('Translation notices, 1 not read');

    $page->click('.rg-admin-translation-notices__bell');
    waitForScript($page, "document.querySelector('#rg-admin-translation-notices') !== null", true);

    // Drawn at the end of the page, not inside the top bar, and on top of what is at its centre.
    expect($page->script("document.querySelector('#rg-admin-translation-notices').closest('.rg-admin-shell-topbar') === null"))->toBeTrue()
        ->and($page->script("(() => { const drawer = document.querySelector('#rg-admin-translation-notices'); const box = drawer.getBoundingClientRect(); return drawer.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2)) })()"))->toBeTrue()
        ->and($page->script("document.querySelector('#rg-admin-translation-notices').textContent"))->toContain('was not accepted.')->toContain('One word is enough.');

    // Focus is in the drawer, as its trap takes it a moment after it is drawn; the Escape is pressed there, where a
    // keyboard user's is. Pressed on the drawer before then, it forced focus into it ahead of the trap, which then
    // had nothing to hand back.
    waitForScript($page, "document.activeElement?.closest('#rg-admin-translation-notices') !== null", true);
    $page->keys(':focus', 'Escape');
    waitForScript($page, "document.querySelector('#rg-admin-translation-notices') === null && document.activeElement?.classList.contains('rg-admin-translation-notices__bell')", true);

    expect($page->script("document.querySelector('.rg-admin-translation-notices__bell').getAttribute('aria-label')"))->toBe('Translation notices');

    $page->assertNoJavaScriptErrors();
});

it('switches the target language on the server, keeping it in the URL', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'q' => 'votes_count'], false), 1440, 900);

    $page->keys('#rg-admin-site-texts-target-trigger', 'Enter');
    waitForScript($page, 'document.activeElement?.id', 'rg-admin-site-texts-target-search');
    $page->typeSlowly('#rg-admin-site-texts-target-search', 'Ukrainian', 30);
    waitForScript($page, "[...document.querySelectorAll('#rg-admin-site-texts-target-listbox [role=option]')].filter((option) => option.style.display !== 'none').map((option) => option.dataset.value).join()", 'uk');
    $page->keys('#rg-admin-site-texts-target-search', 'Enter');

    waitForScript($page, "new URLSearchParams(location.search).get('locale')", 'uk');
    waitForScript($page, "document.querySelector('[data-key=\"ui.voting.votes_count\"] [role=\"cell\"]:last-child dd')?.getAttribute('lang')", 'uk');

    $page->assertNoJavaScriptErrors();
});

it('lists a checked line under Reviewed and sends it back to be checked again', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'key' => 'ui.nav.hot'], false), 1440, 900);

    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__looks-right');
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-translation-row__note').textContent.startsWith('Checked by')", true);

    // The Reviewed choice of the filter lists it, and only what is checked.
    $page->click('[role="radiogroup"] [role="radio"]:nth-child(3)');
    waitForScript($page, "new URL(location.href).searchParams.get('mode') === 'reviewed'", true);
    waitForScript($page, "[...document.querySelectorAll('[data-key]')].map((row) => row.dataset.key).join() === 'ui.nav.hot'", true);

    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__review-again');

    // Not reviewed again: it leaves the Reviewed list, and nothing records its check.
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"]') === null", true);

    expect(SiteTextReview::query()->where('locale', 'bg')->where('key', 'ui.nav.hot')->exists())->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('opens no form on a line while its check is taken back, and takes no check while its form is open or its draft on its way', function () {
    useScriptedTranslationProvider(answeringTranslationProvider(['Актуални', 'Горещи']));
    $this->actingAs(User::factory()->translator()->create());
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'q' => 'nav.hot'], false), 1440, 900);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';

    // An AI draft of the line, its answer held back: meanwhile the line takes no check.
    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgReleaseDraft = resolve)

            data.server = () => ({ ...wire, aiDraft: (...args) => held.then(() => wire.aiDraft(...args)) })
            window.rgDrafted = data.draftWithAi('ui.nav.hot').then(() => { data.server = () => wire; window.rgDraftDone = true })
        })()
    JS);

    waitForScript($page, "{$data}.drafting === 'ui.nav.hot'", true);

    expect($page->script("document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__looks-right').getAttribute('aria-disabled')"))->toBe('true');

    $page->script("{$data}.markReviewed('ui.nav.hot')");

    expect($page->script("{$data}.marking"))->toBeNull();

    // The draft comes into its form, and the form is put away.
    $page->script('window.rgReleaseDraft()');
    waitForScript($page, 'window.rgDraftDone === true', true);
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__editor textarea')?.value", 'Актуални');
    $page->script("{$data}.cancelSuggest()");
    waitForScript($page, "{$data}.editing === null", true);

    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__looks-right');
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-translation-row__note').textContent.startsWith('Checked by')", true);

    // Review again, its answer held back.
    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            data.server = () => ({ ...wire, reviewAgain: (...args) => held.then(() => wire.reviewAgain(...args)) })
            window.rgAsked = data.reviewAgain('ui.nav.hot').then(() => window.rgAnswered = true)
        })()
    JS);

    waitForScript($page, "{$data}.marking === 'ui.nav.hot'", true);

    // Meanwhile no form of the line opens, nor an AI draft of it.
    expect($page->script("document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__suggest').getAttribute('aria-disabled')"))->toBe('true');

    $page->script("(() => { {$data}.startSuggest('ui.nav.hot', 'translation'); {$data}.startSuggest('ui.nav.hot', 'question'); {$data}.draftWithAi('ui.nav.hot') })()");

    expect($page->script("{$data}.editing === null && {$data}.drafting === null"))->toBeTrue();

    $page->script('window.rgRelease()');
    waitForScript($page, 'window.rgAnswered === true', true);

    // Not reviewed again: its form opens now, and while it is open the line takes no check.
    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__suggest');
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__editor') !== null", true);

    expect($page->script("document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__looks-right').disabled"))->toBeTrue();

    $page->assertNoJavaScriptErrors();
});

it('keeps a line whose form is open in the list when its check is taken back elsewhere, until the form closes', function () {
    $this->actingAs($translator = User::factory()->translator()->create());
    $fingerprint = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint();
    $review = app(MarkSiteTextReviewedAction::class)->handle($translator, 'ui.nav.hot', 'bg', $fingerprint);
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'mode' => 'reviewed'], false), 1440, 900);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';
    $hidden = "document.querySelector('[data-key=\"ui.nav.hot\"]') === null";

    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__suggest');
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__editor textarea') !== null", true);
    $page->script(<<<'JS'
        (() => {
            const field = document.querySelector('[data-key="ui.nav.hot"] .rg-admin-site-text__editor textarea')

            field.value = 'Горещо'
            field.dispatchEvent(new Event('input', { bubbles: true }))
        })()
    JS);

    // Another tab takes the check back; Context then reads the line afresh, Not reviewed now.
    app(ReopenSiteTextReviewAction::class)->handle($translator, 'ui.nav.hot', 'bg', $fingerprint, $review->stamp());
    $page->click('[data-key="ui.nav.hot"] .rg-admin-translation-row__context');
    waitForScript($page, "{$data}.texts['ui.nav.hot'].state", 'unreviewed');
    $page->script("{$data}.closeContext()");

    // The form, and what is in it, stays to hand under Reviewed.
    expect($page->script($hidden))->toBeFalse()
        ->and($page->script("document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__editor textarea').value"))->toBe('Горещо');

    // Once it closes, the line follows the filter again, and focus goes on to the search field.
    $page->script("{$data}.cancelSuggest()");
    waitForScript($page, $hidden, true);
    waitForScript($page, 'document.activeElement?.id', 'rg-admin-site-texts-search');

    $page->assertNoJavaScriptErrors();
});

it('dims a line under a moving veil while the AI drafts it from its row, never over an open form asking again', function () {
    useScriptedTranslationProvider(answeringTranslationProvider(['Актуални', 'Горещи']));
    $this->actingAs(User::factory()->translator()->create());
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'q' => 'nav.hot'], false), 1440, 900);
    $veiled = "getComputedStyle(document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__drafting')).display !== 'none' && document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__target').classList.contains('rg-admin-site-text__target--drafting')";

    // The answer held back while the veil is looked at.
    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            data.server = () => ({ ...wire, aiDraft: (...args) => held.then(() => wire.aiDraft(...args)) })
            window.rgAsked = data.draftWithAi('ui.nav.hot').then(() => window.rgAnswered = true)
        })()
    JS);

    waitForScript($page, $veiled, true);

    $page->script('window.rgRelease()');
    waitForScript($page, 'window.rgAnswered === true', true);

    // The draft is in its form, and nothing is veiled over it.
    expect($page->script($veiled))->toBeFalse()
        ->and($page->script("document.querySelector('[data-key=\"ui.nav.hot\"] .rg-admin-site-text__editor') !== null"))->toBeTrue();

    // Asked again from the open form: the form says so itself; nothing covers Discard.
    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            data.server = () => ({ ...wire, aiDraft: (...args) => held.then(() => wire.aiDraft(...args)) })
            window.rgAgain = data.draftWithAi('ui.nav.hot')
        })()
    JS);

    waitForScript($page, 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\')).drafting === \'ui.nav.hot\'', true);

    expect($page->script($veiled))->toBeFalse();

    $page->script('window.rgRelease()');
    $page->assertNoJavaScriptErrors();
});

it('draws one page of rows from every line, the next one from the footer, asking the server nothing', function () {
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);
    $keys = siteTextKeysOf('bg');
    $size = SiteTextsPage::PER_PAGE;

    $page->script('window.rgRequests = 0; Livewire.hook("request", () => { window.rgRequests++ })');

    expect(siteTextsScreen($page)['rows'])->toBe(array_slice($keys, 0, $size))
        ->and($page->script("document.querySelector('.rg-admin-pagination__range').textContent.trim()"))->toBe("1–{$size} of ".number_format(count($keys)).' texts');

    $page->click('.rg-admin-pagination [aria-label="Next page"]');

    waitForScript($page, "new URLSearchParams(location.search).get('page')", '2');
    waitForScript($page, "document.querySelector('[role=\"table\"] [role=\"row\"][data-key]')?.dataset.key", $keys[$size]);

    expect(siteTextsScreen($page)['rows'])->toBe(array_slice($keys, $size, $size))
        ->and($page->script("document.querySelector('.rg-admin-pagination [aria-current=\"page\"]').textContent.trim()"))->toBe('2')
        ->and($page->script('document.activeElement?.getAttribute("aria-label")'))->toBe('Next page')
        ->and($page->script('window.rgRequests'))->toBe(0)
        // Its rows from the top, just below the sticky top bar rather than under it.
        ->and($page->script("Math.round(document.querySelector('[role=\"table\"]').getBoundingClientRect().top) - Math.round(document.querySelector('.rg-admin-shell-topbar').getBoundingClientRect().bottom)"))->toBe(0);

    $page->assertNoJavaScriptErrors();
});

it('searches every line, those on other pages too, and goes back to the first page when the search or a filter changes', function () {
    $keys = siteTextKeysOf('bg');
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'page' => 3], false), 1440, 900);

    expect(siteTextsScreen($page))->toMatchArray(['rows' => array_slice($keys, 2 * SiteTextsPage::PER_PAGE, SiteTextsPage::PER_PAGE), 'search' => '?locale=bg&page=3'])
        ->and(siteTextPageOf('ui.voting.votes_count', 'bg'))->not->toBe(3);

    $page->type('#rg-admin-site-texts-search', 'votes_count');

    waitForScript($page, "document.querySelector('.rg-admin-toolbar__count').textContent.trim().startsWith('1 of')", true);

    expect(siteTextsScreen($page))->toMatchArray(['rows' => ['ui.voting.votes_count'], 'search' => '?locale=bg&q=votes_count']);

    // Cleared: the first page of every line, one page of rows drawn.
    $page->click('#rg-admin-site-texts-search ~ .rg-admin-search__clear');

    waitForScript($page, "document.querySelectorAll('[role=\"table\"] [role=\"row\"][data-key]').length", SiteTextsPage::PER_PAGE);

    expect(siteTextsScreen($page))->toMatchArray(['rows' => array_slice($keys, 0, SiteTextsPage::PER_PAGE), 'search' => '?locale=bg']);

    // From another page, a filter starts its list at the first page too.
    $page->click('.rg-admin-pagination [aria-label="Page 2"]');
    waitForScript($page, "new URLSearchParams(location.search).get('page')", '2');
    $page->click('[role="radiogroup"] [role="radio"]:nth-child(1)');

    waitForScript($page, 'location.search', '?locale=bg&mode=unreviewed');

    expect(siteTextsScreen($page)['rows'])->toBe(array_slice($keys, 0, SiteTextsPage::PER_PAGE));

    // The last page emptied by its lines leaving Not reviewed: the page is the new last one, and stays it
    // when they come back — the list growing again moves no one to another page.
    $last = intdiv(count($keys) - 1, SiteTextsPage::PER_PAGE) + 1;
    $leaving = array_slice($keys, ($last - 1) * SiteTextsPage::PER_PAGE);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';

    $page->script("{$data}.goToPage({$last})");
    waitForScript($page, "new URLSearchParams(location.search).get('page')", (string) $last);
    $page->script(sprintf("(() => { const data = %s; %s.forEach((key) => data.review(key, { state: 'reviewed' })) })()", $data, json_encode($leaving)));
    waitForScript($page, "new URLSearchParams(location.search).get('page')", (string) ($last - 1));

    expect($page->script("(() => { const data = {$data}; return [data.page, data.current, data.pages] })()"))->toBe([$last - 1, $last - 1, $last - 1]);

    $page->script(sprintf("(() => { const data = %s; %s.forEach((key) => data.review(key, { state: 'unreviewed' })) })()", $data, json_encode($leaving)));
    waitForScript($page, "{$data}.pages", $last);

    expect($page->script("(() => { const data = {$data}; return [data.page, data.current] })()"))->toBe([$last - 1, $last - 1])
        ->and(siteTextsScreen($page)['rows'])->toBe(array_slice($keys, ($last - 2) * SiteTextsPage::PER_PAGE, SiteTextsPage::PER_PAGE));

    $page->assertNoJavaScriptErrors();
});

it('opens a link to a line far down the list on the page that holds it, marked and focused', function () {
    $on = siteTextPageOf('ui.voting.votes_count', 'bg');
    $page = visit(SiteTextsPage::getUrl(['locale' => 'bg', 'key' => 'ui.voting.votes_count'], false))->resize(1440, 900);

    expect($on)->toBeGreaterThan(1);

    waitForScript($page, "document.querySelector('[data-key=\"ui.voting.votes_count\"]')?.classList.contains('rg-admin-translation-row--linked') === true", true, 3.0);
    waitForTranslationCenter($page);

    expect(siteTextsScreen($page)['search'])->toBe("?locale=bg&page={$on}")
        ->and($page->script("document.querySelector('.rg-admin-pagination [aria-current=\"page\"]').textContent.trim()"))->toBe((string) $on)
        ->and($page->script("document.activeElement.closest('[data-key]')?.dataset.key"))->toBe('ui.voting.votes_count');
});

it('keeps what is typed in a line\'s form through another page and a search, saying where it is and taking focus back to it', function () {
    $this->actingAs(User::factory()->translator()->create());
    $on = siteTextPageOf('ui.nav.hot', 'bg');
    $other = $on === 1 ? 2 : 1;
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'key' => 'ui.nav.hot'], false), 1440, 900);
    $field = '[data-key="ui.nav.hot"] .rg-admin-site-text__editor textarea';
    $strip = "getComputedStyle(document.querySelector('[data-strip=\"open-form\"]')).display !== 'none'";

    $page->click('[data-key="ui.nav.hot"] .rg-admin-site-text__suggest');
    waitForScript($page, "document.querySelector('{$field}') !== null", true);
    $page->script(<<<'JS'
        (() => {
            const field = document.querySelector('[data-key="ui.nav.hot"] .rg-admin-site-text__editor textarea')

            field.value = 'Горещо'
            field.dispatchEvent(new Event('input', { bubbles: true }))
        })()
    JS);

    expect($page->script($strip))->toBeFalse();

    // Another page: the row and its form leave the screen, and a strip says where the form is.
    $page->click(".rg-admin-pagination [aria-label=\"Page {$other}\"]");
    waitForScript($page, "document.querySelector('[data-key=\"ui.nav.hot\"]') === null", true);
    waitForScript($page, $strip, true);

    expect($page->script("document.querySelector('[data-strip=\"open-form\"]').innerText.trim()"))->toStartWith("A suggestion for ui.nav.hot is still being written, on page {$on}.");

    // Show it: its page again, the form as it was left, focus in it.
    $page->click('[data-strip="open-form"] button');

    waitForScript($page, "document.activeElement?.matches('{$field}') ? document.activeElement.value : null", 'Горещо');

    expect($page->script($strip))->toBeFalse();

    // A search that would leave the line out keeps it, and its form, in the list.
    $page->type('#rg-admin-site-texts-search', 'votes_count');
    waitForScript($page, "new URLSearchParams(location.search).get('q')", 'votes_count');

    expect(siteTextsScreen($page)['rows'])->toEqualCanonicalizing(['ui.nav.hot', 'ui.voting.votes_count'])
        ->and($page->script("document.querySelector('{$field}').value"))->toBe('Горещо')
        ->and(SiteTextSuggestion::query()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});

it('leaves the list where the translator took it when a line\'s check comes back after a search or another page', function () {
    $keys = siteTextKeysOf('bg');
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';
    // Looks right on a line, its answer held back until window.rgRelease() is called.
    $markHeld = fn (string $key) => $page->script(sprintf(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            window.rgAnswered = false
            data.server = () => ({ ...wire, markReviewed: (...args) => held.then(() => wire.markReviewed(...args)) })
            data.markReviewed(%s).then(() => { data.server = () => wire; window.rgAnswered = true })
        })()
    JS, json_encode($key)));

    expect(siteTextPageOf('ui.voting.votes_count', 'bg'))->toBeGreaterThan(1);

    // A search typed meanwhile: focus stays in the field, not on the next line's Looks right.
    $markHeld($keys[0]);
    waitForScript($page, "{$data}.marking", $keys[0]);
    $page->type('#rg-admin-site-texts-search', 'votes_count');
    waitForScript($page, "new URLSearchParams(location.search).get('q')", 'votes_count');
    $page->script('window.rgRelease()');
    waitForScript($page, 'window.rgAnswered', true);
    waitForTwoFrames($page);

    expect($page->script('document.activeElement?.id'))->toBe('rg-admin-site-texts-search')
        ->and(siteTextsScreen($page)['rows'])->toBe(['ui.voting.votes_count'])
        ->and(SiteTextReview::query()->where('locale', 'bg')->where('key', $keys[0])->exists())->toBeTrue();

    // Another page chosen meanwhile: it stays on screen, focus on what was pressed.
    $page->click('#rg-admin-site-texts-search ~ .rg-admin-search__clear');
    waitForScript($page, "document.querySelectorAll('[role=\"table\"] [role=\"row\"][data-key]').length", SiteTextsPage::PER_PAGE);
    $markHeld($keys[1]);
    waitForScript($page, "{$data}.marking", $keys[1]);
    $page->click('.rg-admin-pagination [aria-label="Next page"]');
    waitForScript($page, "new URLSearchParams(location.search).get('page')", '2');
    $page->script('window.rgRelease()');
    waitForScript($page, 'window.rgAnswered', true);
    waitForTwoFrames($page);

    expect(siteTextsScreen($page))->toMatchArray(['rows' => array_slice($keys, SiteTextsPage::PER_PAGE, SiteTextsPage::PER_PAGE), 'search' => '?locale=bg&page=2'])
        ->and($page->script('document.activeElement?.getAttribute("aria-label")'))->toBe('Next page')
        ->and($page->script("{$data}.texts['{$keys[1]}'].state"))->toBe('reviewed');

    $page->assertNoJavaScriptErrors();
});

it('leaves the page on screen when a line\'s check is taken back after another page was chosen', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    app(MarkSiteTextReviewedAction::class)->handle($admin, 'ui.nav.hot', 'bg', app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint());
    $on = siteTextPageOf('ui.nav.hot', 'bg');
    $other = $on === 1 ? 2 : 1;
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'page' => $on], false), 1440, 900);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';

    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            data.server = () => ({ ...wire, reviewAgain: (...args) => held.then(() => wire.reviewAgain(...args)) })
            data.reviewAgain('ui.nav.hot').then(() => window.rgAnswered = true)
        })()
    JS);

    waitForScript($page, "{$data}.marking", 'ui.nav.hot');
    $page->click(".rg-admin-pagination [aria-label=\"Page {$other}\"]");
    waitForScript($page, "new URLSearchParams(location.search).get('page')", $other === 1 ? null : (string) $other);
    $page->script('window.rgRelease()');
    waitForScript($page, 'window.rgAnswered === true', true);
    waitForTwoFrames($page);

    // Not reviewed again, and the page chosen still on screen: nothing took focus back to the line.
    expect($page->script("{$data}.texts['ui.nav.hot'].state"))->toBe('unreviewed')
        ->and($page->script("{$data}.current"))->toBe($other)
        ->and($page->script("document.querySelector('[data-key=\"ui.nav.hot\"]')"))->toBeNull()
        ->and($page->script("document.activeElement?.closest('[data-key]') ?? null"))->toBeNull()
        ->and(SiteTextReview::query()->where('locale', 'bg')->where('key', 'ui.nav.hot')->exists())->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('hands focus to the page left on screen when a check that comes back after another page takes that page away, unless it was taken meanwhile', function () {
    // 25 lines still to check, 26 checked and the rest checked on an older English: Reviewed is two pages,
    // the second holding one line, and Not reviewed is one page short of that.
    $reviewer = User::factory()->admin()->create();
    $present = array_values(array_filter(app(SiteTextCatalog::class)->texts('bg'), fn (SiteText $text): bool => ! $text->isMissing()));
    $now = now();
    $rows = array_map(fn (SiteText $text, int $index): array => [
        'locale' => 'bg', 'key' => $text->key, 'english' => $index < SiteTextsPage::PER_PAGE + 1 ? $text->english : 'An older English', 'translation' => (string) $text->translation,
        'reviewed_by' => $reviewer->id, 'reviewed_at' => $now, 'check_id' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
    ], array_slice($present, SiteTextsPage::PER_PAGE), array_keys(array_slice($present, SiteTextsPage::PER_PAGE)));
    collect($rows)->chunk(200)->each(fn ($chunk) => SiteTextReview::query()->insert($chunk->values()->all()));

    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'mode' => 'reviewed'], false), 1440, 900);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';
    // A line's check or its taking back, its answer held back until window.rgRelease() is called.
    $held = fn (string $method) => $page->script(sprintf(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            window.rgAnswered = false
            data.server = () => ({ ...wire, [%1$s]: (...args) => held.then(() => wire[%1$s](...args)) })
            data[%1$s](data.matches[0]).then(() => { data.server = () => wire; window.rgAnswered = true })
        })()
    JS, json_encode($method)));
    // The second page chosen while the answer is held; the answer takes its one line away, and with it the page.
    $secondPageGoes = function () use ($page, $data): void {
        waitForScript($page, "{$data}.pages", 2);
        waitForScript($page, "{$data}.marking !== null", true);
        $page->click('.rg-admin-pagination [aria-label="Page 2"]');
        waitForScript($page, "new URLSearchParams(location.search).get('page')", '2');
        waitForScript($page, 'document.activeElement?.getAttribute("aria-label")', 'Page 2');
        $page->script('window.rgRelease()');
        waitForScript($page, 'window.rgAnswered', true);
        waitForTwoFrames($page);
    };

    // Taken back under Reviewed: the page it leaves on screen is the first, and focus goes to it.
    $held('reviewAgain');
    $secondPageGoes();

    expect($page->script("{$data}.current"))->toBe(1)
        ->and($page->script("{$data}.shown"))->toBe(SiteTextsPage::PER_PAGE)
        ->and($page->script('[document.activeElement?.getAttribute("aria-label"), document.activeElement?.getAttribute("aria-current")]'))->toBe(['Page 1', 'page']);

    // Checked under Not reviewed, the line taken back making it two pages: the same.
    $page->click('[role="radiogroup"] [role="radio"]:nth-child(1)');
    waitForScript($page, "new URLSearchParams(location.search).get('mode')", 'unreviewed');
    $held('markReviewed');
    $secondPageGoes();

    expect($page->script("{$data}.current"))->toBe(1)
        ->and($page->script("{$data}.shown"))->toBe(SiteTextsPage::PER_PAGE)
        ->and($page->script('[document.activeElement?.getAttribute("aria-label"), document.activeElement?.getAttribute("aria-current")]'))->toBe(['Page 1', 'page']);

    // Under Reviewed again, the search taken before the rows are drawn again: focus stays there.
    $page->click('[role="radiogroup"] [role="radio"]:nth-child(3)');
    waitForScript($page, "new URLSearchParams(location.search).get('mode')", 'reviewed');
    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const afterDrawn = data.afterDrawn

            data.afterDrawn = (callback) => afterDrawn.call(data, () => {
                document.getElementById('rg-admin-site-texts-search').focus()
                data.afterDrawn = afterDrawn
                callback()
            })
        })()
    JS);
    $held('reviewAgain');
    $secondPageGoes();

    expect($page->script("{$data}.current"))->toBe(1)
        ->and($page->script('document.activeElement?.id'))->toBe('rg-admin-site-texts-search');

    $page->assertNoJavaScriptErrors();
});

it('opens no AI draft on a line another page was chosen over while it was on its way', function () {
    useScriptedTranslationProvider(answeringTranslationProvider(['Актуални']));
    $this->actingAs(User::factory()->translator()->create());
    $on = siteTextPageOf('ui.nav.hot', 'bg');
    $other = $on === 1 ? 2 : 1;
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg', 'page' => $on], false), 1440, 900);
    $data = 'Alpine.$data(document.querySelector(\'[x-data*="rgAdminSiteTexts"]\'))';

    $page->script(<<<'JS'
        (() => {
            const data = Alpine.$data(document.querySelector('[x-data*="rgAdminSiteTexts"]'))
            const wire = data.server()
            const held = new Promise((resolve) => window.rgRelease = resolve)

            data.server = () => ({ ...wire, aiDraft: (...args) => held.then(() => wire.aiDraft(...args)) })
            data.draftWithAi('ui.nav.hot').then(() => window.rgAnswered = true)
        })()
    JS);

    waitForScript($page, "{$data}.drafting", 'ui.nav.hot');
    $page->click(".rg-admin-pagination [aria-label=\"Page {$other}\"]");
    waitForScript($page, "{$data}.current", $other);
    $page->script('window.rgRelease()');
    waitForScript($page, 'window.rgAnswered === true', true);

    // No form opened out of sight, so every row on the page shown can still open its own.
    expect($page->script("{$data}.editing"))->toBeNull()
        ->and($page->script("{$data}.drafting"))->toBeNull()
        ->and($page->script("getComputedStyle(document.querySelector('[data-strip=\"open-form\"]')).display"))->toBe('none')
        ->and($page->script("[...document.querySelectorAll('[role=\"table\"] [data-key] .rg-admin-site-text__suggest, [role=\"table\"] [data-key] .rg-admin-site-text__ai')].every((button) => ! button.disabled && button.getAttribute('aria-disabled') !== 'true')"))->toBeTrue();

    waitForScript($page, "[...document.querySelectorAll('.rg-admin-toast .rg-admin-toast__text')].at(-1)?.textContent.trim()", 'That line is on another page now, so its draft was not opened. Ask again from its page.');

    expect(SiteTextSuggestion::query()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});

it('draws a line holding markup as text, in English and in the language, each placeholder still set apart', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['hot' => '<b onmouseover="window.rgInjected = true">Hot</b> :count']],
        'bg' => ['ui' => ['hot' => '<img src=x onerror="window.rgInjected = true"> :count']],
    ]));
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);

    expect($page->script(<<<'JS'
        (() => {
            const row = document.querySelector('[data-key="ui.hot"]')
            const [english, translation] = [...row.querySelectorAll(':scope > [role="cell"]')].slice(1).map((cell) => cell.querySelector('.rg-admin-translation-row__source'))

            return {
                // Nothing of the text became an element: only the placeholder's own mark.
                elements: [english, translation].map((source) => [...source.querySelectorAll('*')].map((element) => element.tagName.toLowerCase())),
                english: english.textContent,
                translation: translation.textContent,
                placeholders: [...row.querySelectorAll('.rg-admin-site-text__placeholder')].map((placeholder) => placeholder.textContent),
                chips: [...row.querySelectorAll('.rg-admin-constraint-chip--placeholder')].map((chip) => chip.textContent),
                injected: window.rgInjected ?? null,
            }
        })()
    JS))->toBe([
        'elements' => [['bdi'], ['bdi']],
        'english' => '<b onmouseover="window.rgInjected = true">Hot</b> :count',
        'translation' => '<img src=x onerror="window.rgInjected = true"> :count',
        'placeholders' => [':count', ':count'],
        'chips' => [':count'],
        'injected' => null,
    ]);

    $page->assertNoJavaScriptErrors();
});

it('draws each part of a row for the lines it belongs to and no others', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['plain' => 'Plain', 'changed' => 'Hello there', 'rewritten' => 'Rewritten', 'gone' => 'Gone', 'same' => 'OK', 'noted' => 'Noted', 'votes' => ':count votes']],
        'bg' => ['ui' => ['plain' => 'Обикновен', 'changed' => 'Здравейте', 'rewritten' => 'Пренаписано', 'same' => 'OK', 'noted' => 'Отбелязано', 'votes' => ':count гласа']],
    ]));
    // Checked on English since changed, and on a text since replaced.
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => 'ui.changed', 'english' => 'Hello', 'translation' => 'Здравейте', 'reviewed_at' => now()]);
    SiteTextReview::query()->create(['locale' => 'bg', 'key' => 'ui.rewritten', 'english' => 'Rewritten', 'translation' => 'Старо', 'reviewed_at' => now()]);
    SiteTextNote::query()->create(['key' => 'ui.noted', 'note' => 'Said with a smile.', 'updated_by' => User::factory()->admin()->create()->id]);
    suggestFor(User::factory()->translator()->create(), 'ui.votes', 'bg', 'translation', 'Гласове: :count');
    $page = visitTranslationCenter(SiteTextsPage::getUrl(['locale' => 'bg'], false), 1440, 900);

    expect($page->script(<<<'JS'
        (() => {
            const rows = [...document.querySelectorAll('[role="table"] [role="row"][data-key]')]
            const where = (test) => rows.filter(test).map((row) => row.dataset.key)
            const has = (selector, text = null) => (row) => [...row.querySelectorAll(selector)].some((element) => text === null || element.textContent.trim() === text)

            return {
                rows: rows.map((row) => row.dataset.key),
                outdated: where((row) => row.classList.contains('rg-admin-translation-row--outdated')),
                englishChange: where(has('.rg-admin-translation-row__previous-label', 'Changed since it was checked')),
                changes: where(has('.rg-admin-translation-row__changes del, .rg-admin-translation-row__changes ins')),
                checked: where(has('.rg-admin-translation-row__previous-label', 'When it was checked')),
                checkedText: document.querySelector('[data-key="ui.rewritten"] .rg-admin-translation-row__previous .rg-admin-translation-row__source')?.textContent ?? null,
                missing: where(has('.rg-admin-badge', 'Missing')),
                same: where(has('.rg-admin-translation-row__meta span', 'Same as English')),
                waiting: where(has('a[href*="suggestions"]', '1 waiting: suggestions and questions about ui.votes')),
                note: where(has('.rg-admin-site-text__note')),
                noteText: document.querySelector('[data-key="ui.noted"] .rg-admin-site-text__note span:last-child')?.textContent ?? null,
                chips: where(has('.rg-admin-constraint-chip--placeholder', ':count')),
            }
        })()
    JS))->toBe([
        'rows' => ['ui.plain', 'ui.changed', 'ui.rewritten', 'ui.gone', 'ui.same', 'ui.noted', 'ui.votes'],
        'outdated' => ['ui.changed', 'ui.rewritten'],
        'englishChange' => ['ui.changed'],
        'changes' => ['ui.changed'],
        'checked' => ['ui.rewritten'],
        'checkedText' => 'Старо',
        'missing' => ['ui.gone'],
        'same' => ['ui.same'],
        'waiting' => ['ui.votes'],
        'note' => ['ui.noted'],
        'noteText' => 'Said with a smile.',
        'chips' => ['ui.votes'],
    ]);

    $page->assertNoJavaScriptErrors();
});
