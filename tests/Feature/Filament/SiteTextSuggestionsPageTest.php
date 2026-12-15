<?php

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\SiteTextSuggestionsPage;
use App\Models\ProjectSettings;
use App\Models\SiteTextSuggestion;
use App\Models\User;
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
        ->and(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('client')['texts'][array_search('ui.nav.hot', array_column(app(SiteTextCatalog::class)->texts('bg'), 'key'), true)]['mine'][0]['id'])->toBe($suggestion->id);

    $page->call('suggestChange', 'ui.nav.hot', 'bg', 'translation', ['Популярни :count'], null, $text->fingerprint())
        ->assertReturned(fn (array $answer): bool => $answer['suggested'] === false && $answer['field'] === true);

    $page->call('withdrawSuggestion', $suggestion->id, 'bg')->assertReturned(['withdrawn' => true, 'mine' => []]);

    expect($suggestion->fresh()->status)->toBe(SiteTextSuggestionStatus::Withdrawn);
});

it('tells a translator in the row what became of their suggestion', function () {
    $this->actingAs($translator = User::factory()->translator()->create());
    waitingSuggestion(['author_id' => $translator->id, 'status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'One word is enough.']);

    $texts = Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('client')['texts'];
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

    foreach (['ui.nav.hot', 'ui.nav.new'] as $key) {
        $row = (string) livewireFragment($page, "//*[@role='table']//*[@role='row'][@data-key='{$key}']");

        expect(substr_count($row, 'class="rg-admin-site-text__editor"'))->toBe(1, $key)
            ->and(substr_count($row, 'class="rg-admin-site-text__mine"'))->toBe(1, $key);
    }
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
        ->and(SiteTextSuggestionsPage::getNavigationBadgeTooltip())->toBe('Waiting for a decision');
});

it('shows a translator their own latest suggestion of each kind in a line\'s row', function () {
    $translator = User::factory()->translator()->create();
    $this->actingAs($translator);
    $translation = waitingSuggestion(['author_id' => $translator->id]);
    $english = waitingSuggestion(['author_id' => $translator->id, 'locale' => 'en', 'kind' => SiteTextSuggestionKind::English, 'current' => trans('ui.nav.hot', [], 'en'), 'english' => null, 'proposed' => 'Trending']);

    $text = collect(Livewire::withQueryParams(['locale' => 'bg'])->test(SiteTextsPage::class)->viewData('client')['texts'])->firstWhere('key', 'ui.nav.hot');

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
