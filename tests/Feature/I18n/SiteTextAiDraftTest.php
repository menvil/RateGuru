<?php

use App\Actions\Translations\DraftSiteTextTranslationAction;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\SiteTextsPage;
use App\Models\ProjectSettings;
use App\Models\SiteTextSuggestion;
use App\Models\TranslationAiProviderCall;
use App\Models\User;
use App\Support\Locale\PluralForms;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\TranslationEngine\Data\TranslationItem;
use App\Support\TranslationEngine\Data\TranslationProviderResponse;
use App\Support\TranslationEngine\Enums\TranslationDataClassification;
use App\Support\TranslationEngine\Enums\TranslationErrorCode;
use App\Support\Translations\SiteTextAiDraft;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * An AI draft of one line of the site's own text in one language: the line
 * found again in the release, described to the engine — form by form for a
 * line with a number — and handed back, stored nowhere. Every refusal happens
 * before the engine is asked.
 */
function draftSiteText(string $key, string $locale, ?User $actor = null, ?string $fingerprint = null): SiteTextAiDraft
{
    return app(DraftSiteTextTranslationAction::class)->handle(
        $actor ?? User::factory()->translator()->create(),
        $key,
        $locale,
        $fingerprint ?? app(SiteTextCatalog::class)->find($key, $locale)->fingerprint(),
    );
}

/** A provider that answers each item with its own id, so the forms show which item each came from. */
function echoingTranslationProvider(): ScriptedTranslationProvider
{
    return new ScriptedTranslationProvider(
        static fn (TranslationBatchRequest $request): TranslationProviderResponse => scriptedTranslationResponse($request, array_map(
            static fn (TranslationItem $item): array => ['id' => $item->id, 'text' => "[{$item->id}] {$item->sourceText}"],
            $request->items,
        )),
    );
}

beforeEach(function () {
    ProjectSettings::factory()->create();
    Http::preventStrayRequests();
});

it('drafts a line without a number as one item, with what it is and how the other languages say it', function () {
    $provider = useScriptedTranslationProvider(answeringTranslationProvider(['Актуални']));

    $draft = draftSiteText('ui.nav.hot', 'bg');
    $item = $provider->received[0]->items[0];

    expect($draft->forms)->toBe(['Актуални'])
        ->and([$draft->provider, $draft->model])->toBe(['scripted', 'scripted-model'])
        ->and($provider->received)->toHaveCount(1)
        ->and($provider->received[0]->dataClassification)->toBe(TranslationDataClassification::PublicContent)
        ->and($item->sourceText)->toBe(trans('ui.nav.hot', [], 'en'))
        ->and($item->contentType)->toBe('site_texts.ui')
        ->and($item->context)->toContain('Key: ui.nav.hot')
        ->and($item->existingTranslations)->toHaveKey('uk', trans('ui.nav.hot', [], 'uk'))
        // Neither English, which is the source, nor the language being drafted.
        ->and($item->existingTranslations)->not->toHaveKey('en')
        ->and($item->existingTranslations)->not->toHaveKey('bg');
});

it('drafts a line with a number form by form, as many as the language has, each from the English its numbers show', function () {
    $provider = useScriptedTranslationProvider(echoingTranslationProvider());

    $draft = draftSiteText('ui.voting.votes_count', 'uk');
    $items = $provider->received[0]->items;

    // Ukrainian's three: 1, 21, 31… reads the English for one; 2, 3, 4… and 0, 5, 6… the English for many.
    expect(array_map(fn (TranslationItem $item): string => $item->sourceText, $items))->toBe([':count vote', ':count votes', ':count votes'])
        ->and(array_map(fn (TranslationItem $item): array => $item->placeholders, $items))->toBe([[':count'], [':count'], [':count']])
        ->and($items[1]->context)->toContain('Form: what the line says for numbers like 2, 3, 4…')
        // The other languages' lines, written in their own forms, are not sent with a form.
        ->and($items[0]->existingTranslations)->toBe([])
        ->and($draft->forms)->toBe(['[ui.voting.votes_count#0] :count vote', '[ui.voting.votes_count#1] :count votes', '[ui.voting.votes_count#2] :count votes']);
});

it('drafts a line written with conditions as the language\'s forms, the conditions left behind', function () {
    $provider = useScriptedTranslationProvider(echoingTranslationProvider());

    draftSiteText('ui.waiting_votes.bar_waiting', 'bg');

    expect(array_map(fn (TranslationItem $item): string => $item->sourceText, $provider->received[0]->items))
        ->toBe([':count vote not counted yet', ':count votes not counted yet']);
});

it('stores nothing: a draft becomes a suggestion only when it is sent', function () {
    useScriptedTranslationProvider(answeringTranslationProvider(['Актуални']));
    $translator = User::factory()->translator()->create();
    DB::enableQueryLog();

    draftSiteText('ui.nav.hot', 'bg', $translator);

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => preg_match('/^(insert|update|delete)/i', $query) === 1 && ! str_contains($query, 'translation_ai'))->all())->toBe([])
        ->and(SiteTextSuggestion::query()->count())->toBe(0);
});

it('refuses before asking the engine', function (string $role, string $key, string $locale, ?string $fingerprint, string $reason) {
    $provider = useScriptedTranslationProvider(answeringTranslationProvider(['x']));
    $user = User::factory()->{$role}()->create();

    expect(siteTextRefusal(fn () => app(DraftSiteTextTranslationAction::class)->handle($user, $key, $locale, $fingerprint ?? app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint())))->toBe($reason)
        ->and($provider->received)->toBe([]);
})->with([
    'a moderator' => ['moderator', 'ui.nav.hot', 'bg', null, 'not_allowed'],
    'English' => ['translator', 'ui.nav.hot', 'en', null, 'unknown_locale'],
    'a language not installed' => ['translator', 'ui.nav.hot', 'xx', null, 'unknown_locale'],
    'an unknown line' => ['translator', 'ui.nav.cold', 'bg', null, 'unknown_text'],
    'a line changed since' => ['translator', 'ui.nav.hot', 'bg', 'stale', 'changed'],
]);

it('says why the engine gave no draft, as Translation Center does', function () {
    useScriptedTranslationProvider(answeringTranslationProvider([TranslationErrorCode::ProviderTimeout]));

    expect(siteTextRefusal(fn () => draftSiteText('ui.nav.hot', 'bg')))->toBe('ai_failed');
});

it('hands a draft to the page with its forms named, and a refusal as one', function () {
    useScriptedTranslationProvider(answeringTranslationProvider([':count голос']));
    $this->actingAs(User::factory()->translator()->create());
    $text = app(SiteTextCatalog::class)->find('ui.voting.votes_count', 'uk');

    Livewire::withQueryParams(['locale' => 'uk'])->test(SiteTextsPage::class)
        ->call('aiDraft', 'ui.voting.votes_count', 'uk', $text->fingerprint())
        ->assertReturned(fn (array $answer): bool => $answer['drafted'] === true
            && $answer['forms'] === [':count голос', ':count голос', ':count голос']
            && $answer['names'] === ['1, 21, 31…', '2, 3, 4…', '0, 5, 6…']
            && $answer['by'] === 'scripted · scripted-model')
        ->call('aiDraft', 'ui.voting.votes_count', 'uk', 'stale')
        ->assertReturned(fn (array $answer): bool => $answer['drafted'] === false && $answer['error'] !== '');
});

it('translates each form from the English one of its numbers shows that keeps every placeholder, then the smallest above zero', function (string $key, string $locale, array $sources) {
    $provider = useScriptedTranslationProvider(echoingTranslationProvider());

    draftSiteText($key, $locale);

    expect(array_map(fn (TranslationItem $item): string => $item->sourceText, $provider->received[0]->items))->toBe($sources);
})->with([
    // French's first form is for 0 and 1: from the English for one, not the English for none.
    'French' => ['ui.voting.votes_count', 'fr', [':count vote', ':count votes']],
    // Ukrainian's first form is for 1, 21, 31…: from what English says for 21, :count kept, not its "{1}" for exactly one.
    'Ukrainian, a condition for one' => ['ui.waiting_votes.title', 'uk', ['Your :count votes are not counted yet', 'Your :count votes are not counted yet', 'Your :count votes are not counted yet']],
    'Ukrainian, two placeholders' => ['ui.waiting_votes.confirm_text', 'uk', array_fill(0, 3, 'When you signed up we sent a link to :email. Open it and your :count votes will be counted.')],
    // One form for every number.
    'Japanese' => ['ui.voting.votes_count', 'ja', [':count vote']],
    // Montenegrin counts as Serbian does.
    'Montenegrin' => ['ui.voting.votes_count', 'cnr', [':count vote', ':count votes', ':count votes']],
]);

it('drafts as many forms as Arabic has, each named', function () {
    useScriptedTranslationProvider(echoingTranslationProvider());

    $draft = draftSiteText('ui.voting.votes_count', 'ar');

    expect($draft->forms)->toHaveCount(6)
        ->and($draft->names)->toHaveCount(6)
        ->and($draft->names[0])->toBe('0');
});

it('refuses a draft that would not do as the line, or says what it says already', function () {
    useScriptedTranslationProvider(answeringTranslationProvider([trans('ui.nav.hot', [], 'bg'), 'Популярни | горещи']));

    expect(siteTextRefusal(fn () => draftSiteText('ui.nav.hot', 'bg')))->toBe('ai_failed')
        ->and(fn () => draftSiteText('ui.nav.hot', 'bg'))->toThrow(CannotSuggestSiteTextChangeException::class, 'The AI’s draft does not fit the line:');
});

it('says plainly when a line cannot be sent to the AI as it is', function () {
    app()->instance(TranslationCatalogInspector::class, catalogFixture([
        'en' => ['ui' => ['blank' => '   ']],
        'bg' => ['ui' => ['blank' => 'x']],
    ]));
    $provider = useScriptedTranslationProvider(answeringTranslationProvider(['x']));

    try {
        draftSiteText('ui.blank', 'bg');
        $message = null;
    } catch (CannotSuggestSiteTextChangeException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toBe('This line cannot be sent to the AI as it is. Write the translation instead.')
        ->and($provider->received)->toBe([]);
})->afterEach(fn () => removeCatalogScratchDirectory($this));

it('records the call as a site text draft, for the language, with an item a form', function () {
    useScriptedTranslationProvider(echoingTranslationProvider());

    draftSiteText('ui.voting.votes_count', 'uk');

    expect(TranslationAiProviderCall::query()->sole()->only(['consumer', 'target_locale', 'item_count']))
        ->toBe(['consumer' => 'site_text_draft', 'target_locale' => 'uk', 'item_count' => 3]);
});

it('lets one person ask for so many drafts a minute, each a paid call', function () {
    $provider = useScriptedTranslationProvider(answeringTranslationProvider(['Актуални']));
    $translator = User::factory()->translator()->create();

    foreach (range(1, DraftSiteTextTranslationAction::PER_MINUTE) as $ask) {
        draftSiteText('ui.nav.hot', 'bg', $translator);
    }

    expect(siteTextRefusal(fn () => draftSiteText('ui.nav.hot', 'bg', $translator)))->toBe('ai_failed')
        ->and($provider->received)->toHaveCount(DraftSiteTextTranslationAction::PER_MINUTE)
        // Someone else asks as before.
        ->and(siteTextRefusal(fn () => draftSiteText('ui.nav.hot', 'bg')))->toBeNull();
});

it('sends an AI draft as the translator\'s suggestion, its forms in the language\'s order, marked as started from one', function () {
    useScriptedTranslationProvider(echoingTranslationProvider());
    $translator = User::factory()->translator()->create();
    $this->actingAs($translator);
    $text = app(SiteTextCatalog::class)->find('ui.voting.votes_count', 'uk');
    $page = Livewire::withQueryParams(['locale' => 'uk'])->test(SiteTextsPage::class);
    $forms = draftSiteText('ui.voting.votes_count', 'uk', $translator)->forms;

    $page->call('suggestChange', 'ui.voting.votes_count', 'uk', 'translation', implode('|', $forms), null, $text->fingerprint(), true)
        ->assertReturned(fn (array $answer): bool => $answer['suggested'] === true);

    // An English suggestion is never one the AI drafted.
    $page->call('suggestChange', 'ui.voting.votes_count', 'uk', 'english', [':count ballot', ':count ballots'], null, $text->fingerprint(), true);

    expect(SiteTextSuggestion::query()->where('kind', 'translation')->sole()->only(['proposed', 'from_ai']))->toBe(['proposed' => implode('|', $forms), 'from_ai' => true])
        ->and(SiteTextSuggestion::query()->where('kind', 'english')->sole()->from_ai)->toBeFalse();
});

it('names a draft\'s forms from the draft itself, a form written for an exact number named for it', function () {
    useScriptedTranslationProvider(answeringTranslationProvider(['{2} :count голоси', ':count голоси', ':count голосів']));

    $draft = draftSiteText('ui.voting.votes_count', 'uk');

    // 2 reads the first form, written for it, with 1, 21…; the second is named from 3 on.
    expect($draft->names)->toBe(app(PluralForms::class)->names('uk', implode('|', $draft->forms)))
        ->and(explode(', ', rtrim($draft->names[0], '…')))->toContain('2')
        ->and(explode(', ', rtrim($draft->names[1], '…')))->not->toContain('2');
});
