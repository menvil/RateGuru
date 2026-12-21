<?php

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\SiteTextSuggestionsPage;
use App\Models\ProjectSettings;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextBatchFile;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Suggestions: an administrator decides the changes translators suggest to
 * the site's own text, and a translator suggests and withdraws them from a
 * line's row in Site texts.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->actingAs(User::factory()->admin()->create());
});

afterEach(fn () => removeCatalogScratchDirectory($this));

function suggestionsPage(array $query = []): Testable
{
    return Livewire::withQueryParams($query)->test(SiteTextSuggestionsPage::class);
}

/** A waiting suggestion for a real line, made on the text — and the English — it has now. */
function waitingSuggestion(array $attributes = []): SiteTextSuggestion
{
    return SiteTextSuggestion::factory()->create(['current' => trans('ui.nav.hot', [], 'bg'), 'english' => trans($attributes['key'] ?? 'ui.nav.hot', [], 'en'), ...$attributes]);
}

it('is for administrators only, beside Translation Center, with how many wait', function () {
    waitingSuggestion();
    waitingSuggestion();

    $this->get(SiteTextSuggestionsPage::getUrl())->assertOk();

    expect(SiteTextSuggestionsPage::getNavigationBadge())->toBe('2');

    foreach ([User::factory()->translator()->create(), User::factory()->moderator()->create(), User::factory()->create()] as $user) {
        $this->actingAs($user)->get(SiteTextSuggestionsPage::getUrl())->assertForbidden();
    }
});

it('lists each tab its own suggestions, narrowed to a language when asked', function () {
    $bg = waitingSuggestion();
    $en = waitingSuggestion(['locale' => 'en', 'kind' => SiteTextSuggestionKind::English, 'current' => trans('ui.nav.hot', [], 'en')]);
    SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални']);

    expect(array_column(suggestionsPage()->viewData('rows'), 'id'))->toEqualCanonicalizing([$bg->id, $en->id])
        ->and(array_column(suggestionsPage(['language' => 'en'])->viewData('rows'), 'id'))->toBe([$en->id])
        ->and(suggestionsPage(['tab' => 'accepted'])->viewData('rows'))->toHaveCount(1)
        ->and(suggestionsPage(['tab' => 'nonsense', 'language' => 'xx'])->get('tab'))->toBe('waiting');
});

it('accepts, accepts as edited, rejects with a reason, and takes an acceptance back', function () {
    $first = waitingSuggestion();
    $page = suggestionsPage();

    $page->call('accept', $first->id)->assertDispatched('rg-admin-toast', tone: 'success');
    expect($first->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted);

    $page->call('reopen', $first->id);
    expect($first->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);

    $page->call('startEdit', $first->id)->set('edited', 'Актуални сега')->call('acceptEdited');
    expect($first->fresh()->only(['status', 'accepted']))->toMatchArray(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални сега']);

    $second = waitingSuggestion(['key' => 'ui.nav.hot', 'author_id' => User::factory()->translator()->create()->id]);
    $first->update(['status' => SiteTextSuggestionStatus::Open]);
    $page->call('startReject', $second->id)->set('reason', '')->call('reject')->assertHasErrors('reason');
    $page->set('reason', 'One word is enough.')->call('reject');

    expect($second->fresh()->only(['status', 'reason']))->toMatchArray(['status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'One word is enough.']);
});

it('keeps an edit that would break the line next to it, accepting nothing', function () {
    $suggestion = waitingSuggestion(['key' => 'auth.throttle', 'current' => trans('auth.throttle', [], 'bg'), 'proposed' => 'Опитайте след :seconds секунди.']);

    suggestionsPage()->call('startEdit', $suggestion->id)->set('edited', 'Опитайте по-късно.')->call('acceptEdited')->assertHasErrors('edited');

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('says when a release changed a line since it was suggested, and closes it as outdated when accepted', function () {
    $suggestion = waitingSuggestion(['current' => 'An older text']);
    $page = suggestionsPage();

    expect($page->viewData('rows')[0]['outdated'])->toBeTrue()
        ->and($page->html())->toContain('A release changed this line since it was suggested.');

    $page->call('accept', $suggestion->id)->assertDispatched('rg-admin-toast', tone: 'error');

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Outdated);
});

it('lets a translator suggest a change from a line\'s row, see it there, and withdraw it', function () {
    $this->actingAs($translator = User::factory()->translator()->create());
    $text = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg');
    $page = Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class);

    $page->call('suggestChange', 'ui.nav.hot', 'bg', 'translation', ['Актуални'], 'Hot means now.', $text->fingerprint())
        ->assertReturned(fn (array $answer): bool => $answer['suggested'] === true
            && $answer['mine']['proposed'] === 'Актуални'
            && $answer['mine']['note'] === 'Your suggestion · waiting for an administrator'
            && $answer['mine']['open'] === true);

    $suggestion = SiteTextSuggestion::query()->sole();

    expect($suggestion->author_id)->toBe($translator->id)
        ->and(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('lines')[array_search('ui.nav.hot', array_column(app(SiteTextCatalog::class)->texts('bg'), 'key'), true)]['mine'][0]['id'])->toBe($suggestion->id);

    $page->call('suggestChange', 'ui.nav.hot', 'bg', 'translation', ['Популярни :count'], null, $text->fingerprint())
        ->assertReturned(fn (array $answer): bool => $answer['suggested'] === false && $answer['field'] === true);

    $page->call('withdrawSuggestion', $suggestion->id, 'bg')->assertReturned(['withdrawn' => true, 'mine' => []]);

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});

it('counts what waits on each line for whoever decides it, and sends a translator no count of anyone\'s', function () {
    $other = User::factory()->translator()->create();
    suggestFor($other, 'ui.nav.hot', 'bg', 'translation', 'Актуални');
    askAbout($other, 'ui.nav.hot', 'bg', 'Is this the feed or the menu?');
    $waiting = fn (): array => array_filter(array_column(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('lines'), 'waiting', 'key'));

    expect($waiting())->toBe(['ui.nav.hot' => 2]);

    // A translator's own suggestion included: what waits is the administrator's to see, on their own page.
    $this->actingAs($translator = User::factory()->translator()->create());
    suggestFor($translator, 'ui.nav.new', 'bg', 'translation', 'Нови');

    expect($waiting())->toBe([]);
});

it('tells a translator in the row what became of their suggestion', function () {
    $this->actingAs($translator = User::factory()->translator()->create());
    waitingSuggestion(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'One word is enough.']);

    $texts = Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('lines');
    $hot = collect($texts)->firstWhere('key', 'ui.nav.hot');

    expect($hot['mine'][0]['note'])->toBe('Your suggestion · not accepted: One word is enough.')
        ->and($hot['mine'][0]['open'])->toBeFalse();
});

it('draws the suggestion form in every row, a line the language lacks included', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New']]],
        'bg' => ['ui' => ['nav' => ['hot' => 'Популярни']]],
    ]));
    $this->actingAs(User::factory()->translator()->create());
    $page = Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class);
    // The one row every line is drawn from in the browser.
    $row = (string) livewireFragment($page, "//*[@role='table']/template[@x-for='text in pageTexts']");

    // Once in the row, outside what draws a line the language has or lacks: so in both.
    expect(substr_count($row, 'class="rg-admin-site-text__editor"'))->toBe(1)
        ->and(substr_count($row, 'class="rg-admin-site-text__mine"'))->toBe(1)
        ->and(livewireDom($row)->query("//*[contains(@class, 'rg-admin-site-text__editor')]/ancestor::template[contains(@x-if, 'text.missing')]")->length)->toBe(0)
        ->and(array_column($page->viewData('lines'), 'missing', 'key'))->toBe(['ui.nav.hot' => false, 'ui.nav.new' => true]);
});

it('takes a suggestion for a line the language lacks as made on the line as it is, not as outdated', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['nav' => ['hot' => 'Hot', 'new' => 'New']]],
        'bg' => ['ui' => ['nav' => ['hot' => 'Популярни']]],
    ]));
    $suggestion = SiteTextSuggestion::factory()->create(['key' => 'ui.nav.new', 'current' => '', 'english' => 'New', 'proposed' => 'Нови']);

    expect(suggestionsPage()->viewData('rows')[0]['outdated'])->toBeFalse();

    suggestionsPage()->call('accept', $suggestion->id);

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Accepted);
});

it('answers a forged suggestion id with a refusal, not an error', function () {
    $suggestion = waitingSuggestion();

    suggestionsPage()->call('accept', 'nope')->assertDispatched('rg-admin-toast', tone: 'error')
        ->call('startEdit', ['x'])->assertSet('editing', null)
        ->call('startReject', '1 or 1=1')->assertSet('rejecting', null)
        ->call('reopen', null)->assertDispatched('rg-admin-toast', tone: 'error');

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Open);
});

it('keeps a reason for rejecting that is too long in its field, with why', function () {
    $suggestion = waitingSuggestion();

    suggestionsPage()->call('startReject', $suggestion->id)
        ->set('reason', str_repeat('a', 501))
        ->call('reject')
        ->assertHasErrors('reason')
        ->assertSet('rejecting', $suggestion->id);

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Open)
        ->and(SiteTextSuggestionsPage::getNavigationBadgeTooltip())->toBe('Waiting for a decision or an answer');
});

it('shows a translator their own latest suggestion of each kind in a line\'s row', function () {
    $translator = User::factory()->translator()->create();
    $this->actingAs($translator);
    $translation = waitingSuggestion(['author_id' => $translator->id]);
    $english = waitingSuggestion(['author_id' => $translator->id, 'locale' => 'en', 'kind' => SiteTextSuggestionKind::English, 'current' => trans('ui.nav.hot', [], 'en'), 'english' => null, 'proposed' => 'Trending']);

    $text = collect(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('lines'))->firstWhere('key', 'ui.nav.hot');

    expect(array_column($text['mine'], 'id'))->toBe([$translation->id, $english->id])
        ->and(array_column($text['mine'], 'kind'))->toBe(['translation', 'english']);
});

it('opens Edit and Reject without marking the untouched field as wrong', function () {
    $suggestion = waitingSuggestion();

    $edit = (string) suggestionsPage()->call('startEdit', $suggestion->id)->html();
    $reject = (string) suggestionsPage()->call('startReject', $suggestion->id)->html();

    expect($edit)->toContain('rg-admin-suggestion-edit-')->not->toContain('aria-invalid="true"')
        ->and($reject)->toContain('rg-admin-suggestion-reason-')->not->toContain('aria-invalid="true"');
});

it('shows a translator, after a withdrawal, what of theirs the row shows now: an earlier one, decided, again', function () {
    $translator = User::factory()->translator()->create();
    $this->actingAs($translator);
    $rejected = waitingSuggestion(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'No.', 'closed_at' => now()]);
    $text = app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg');
    $page = Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class);
    $page->call('suggestChange', 'ui.nav.hot', 'bg', 'translation', ['Горещи'], null, $text->fingerprint());
    $newer = SiteTextSuggestion::query()->where('status', SiteTextSuggestionStatus::Open)->sole();

    $page->call('withdrawSuggestion', $newer->id, 'bg')
        ->assertReturned(fn (array $answer): bool => $answer['withdrawn'] === true && array_column($answer['mine'], 'id') === [$rejected->id])
        ->call('context', 'ui.nav.hot', 'bg')
        ->assertReturned(fn (array $context): bool => $context['fingerprint'] === $text->fingerprint());
});

it('puts the accepted changes in a batch from Accepted, and lists it under Batches to download', function () {
    $bg = waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални']);
    waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'x', 'locale' => 'uk']);

    $page = suggestionsPage(['tab' => 'accepted', 'language' => 'bg']);

    expect($page->html())->toContain('Put 1 in a batch');

    $page->call('makeBatch')
        ->assertSet('tab', 'batches')
        ->assertDispatched('rg-admin-toast', tone: 'success');

    $batch = SiteTextBatch::query()->sole();
    $rows = suggestionsPage(['tab' => 'batches'])->viewData('rows');

    expect($bg->fresh()->batch_id)->toBe($batch->id)
        ->and(SiteTextSuggestion::query()->whereNull('batch_id')->count())->toBe(1)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['id' => $batch->id, 'changes' => 1, 'languages' => 'bg 1'])
        ->and(suggestionsPage(['tab' => 'accepted', 'batch' => (string) $batch->id])->viewData('rows'))->toHaveCount(1)
        ->and(suggestionsPage(['tab' => 'accepted'])->viewData('rows'))->toHaveCount(2);
});

it('downloads a batch as the file the release is made from', function () {
    waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални']);
    suggestionsPage(['tab' => 'accepted'])->call('makeBatch');
    $batch = SiteTextBatch::query()->sole();

    suggestionsPage(['tab' => 'batches'])
        ->call('download', $batch->id)
        ->assertFileDownloaded("rateguru-site-texts-batch-{$batch->id}.json", app(SiteTextBatchFile::class)->json($batch));

    suggestionsPage(['tab' => 'batches'])->call('download', 'nope')->assertDispatched('rg-admin-toast', tone: 'error');
});

it('shows an accepted change in a batch as such, to take out of it before taking it back', function () {
    $suggestion = waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални']);
    suggestionsPage(['tab' => 'accepted'])->call('makeBatch');
    $batch = SiteTextBatch::query()->sole();

    $page = suggestionsPage(['tab' => 'accepted']);

    expect($page->html())->toContain("In batch #{$batch->id}")->toContain('Take out of the batch')->not->toContain('Undo accept')
        ->and($page->html())->not->toContain('in a batch</button>');

    $page->call('reopen', $suggestion->id)->assertDispatched('rg-admin-toast', tone: 'error');
    $page->call('takeOut', $suggestion->id)->assertDispatched('rg-admin-toast', tone: 'success');

    expect($suggestion->fresh()->batch_id)->toBeNull()
        ->and(SiteTextBatch::query()->count())->toBe(0)
        ->and(suggestionsPage(['tab' => 'accepted'])->html())->toContain('Undo accept')->toContain('Put 1 in a batch');
});

it('lets a batch narrow Accepted alone, and only a batch there is', function () {
    expect(suggestionsPage(['tab' => 'waiting', 'batch' => '3'])->get('batch'))->toBe('')
        ->and(suggestionsPage(['tab' => 'accepted', 'batch' => 'x'])->get('batch'))->toBe('')
        ->and(suggestionsPage(['tab' => 'accepted', 'batch' => '3'])->set('tab', 'history')->get('batch'))->toBe('');
});

it('narrows Batches to the batches holding a language\'s changes, and starts a narrowed list from its first page', function () {
    waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални']);
    suggestionsPage(['tab' => 'accepted'])->call('makeBatch');
    waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'x', 'locale' => 'uk']);
    suggestionsPage(['tab' => 'accepted'])->call('makeBatch');

    expect(suggestionsPage(['tab' => 'batches', 'language' => 'uk'])->viewData('rows'))->toHaveCount(1)
        ->and(suggestionsPage(['tab' => 'batches'])->viewData('rows'))->toHaveCount(2)
        ->and(suggestionsPage(['tab' => 'accepted', 'page' => '3'])->set('batch', (string) SiteTextBatch::query()->min('id'))->get('pageNumber'))->toBe(1);
});

it('says of each accepted change whether the running release reads it, and lets a change on the site be reverted', function () {
    $waiting = waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => 'Актуални']);
    $changed = waitingSuggestion(['status' => SiteTextSuggestionStatus::Accepted, 'key' => 'ui.nav.top', 'current' => 'Something it never read', 'accepted' => 'Върхът']);
    $live = waitingSuggestion(['status' => SiteTextSuggestionStatus::Live, 'key' => 'ui.nav.home', 'current' => 'Начало!', 'accepted' => trans('ui.nav.home', [], 'bg'), 'closed_at' => now()]);

    $rows = collect(suggestionsPage(['tab' => 'accepted'])->viewData('rows'))->keyBy('id');
    $accepted = suggestionsPage(['tab' => 'accepted'])->html();

    expect($rows[$waiting->id]['release'])->toBe('waiting')
        ->and($rows[$changed->id]['release'])->toBe('changed')
        ->and($accepted)->toContain('Waiting for a release')->toContain('A release made this line something else since');

    $history = suggestionsPage(['tab' => 'history']);

    expect($history->html())->toContain('On the site')->toContain('Revert');

    $history->call('revert', $live->id)->assertDispatched('rg-admin-toast', tone: 'success');

    expect(SiteTextSuggestion::query()->where('key', 'ui.nav.home')->where('status', SiteTextSuggestionStatus::Accepted)->sole()->accepted)->toBe('Начало!');

    $history->call('revert', $live->id)->assertDispatched('rg-admin-toast', tone: 'error');
});

it('offers Revert only while no other change to the line waits or is accepted', function () {
    $live = waitingSuggestion(['status' => SiteTextSuggestionStatus::Live, 'key' => 'ui.nav.home', 'current' => 'Начало!', 'accepted' => trans('ui.nav.home', [], 'bg'), 'closed_at' => now()]);

    expect(collect(suggestionsPage(['tab' => 'history'])->viewData('rows'))->keyBy('id')[$live->id]['revertable'])->toBeTrue();

    waitingSuggestion(['key' => 'ui.nav.home', 'current' => trans('ui.nav.home', [], 'bg'), 'proposed' => 'Начало']);

    expect(collect(suggestionsPage(['tab' => 'history'])->viewData('rows'))->keyBy('id')[$live->id]['revertable'])->toBeFalse();
});

it('says on Batches, step by step, how a batch reaches the site', function () {
    expect(suggestionsPage(['tab' => 'batches'])->html())->toContain('How a batch reaches the site')
        ->toContain('php artisan rateguru:translations:apply-reviews &lt;file&gt; --check')
        ->toContain('the server never reads the file');
});
