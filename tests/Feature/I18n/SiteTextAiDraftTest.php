<?php

use App\Actions\Translations\DraftSiteTextTranslationAction;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\SiteTextsPage;
use App\Models\ProjectSettings;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\TranslationEngine\Data\TranslationBatchRequest;
use App\Support\TranslationEngine\Data\TranslationItem;
use App\Support\TranslationEngine\Data\TranslationProviderResponse;
use App\Support\TranslationEngine\Enums\TranslationDataClassification;
use App\Support\TranslationEngine\Enums\TranslationErrorCode;
use App\Support\Translations\SiteTextAiDraft;
use App\Support\Translations\SiteTextCatalog;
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

/** Why no draft was made, or null when one was. */
function siteTextDraftRefusal(Closure $draft): ?string
{
    try {
        $draft();
    } catch (CannotSuggestSiteTextChangeException $exception) {
        return $exception->reason;
    }

    return null;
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
        ->and($item->existingTranslations)->not->toHaveKeys(['en', 'bg']);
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
        ->toBe([':count vote waiting', ':count votes waiting']);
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

    expect(siteTextDraftRefusal(fn () => app(DraftSiteTextTranslationAction::class)->handle($user, $key, $locale, $fingerprint ?? app(SiteTextCatalog::class)->find('ui.nav.hot', 'bg')->fingerprint())))->toBe($reason)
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

    expect(siteTextDraftRefusal(fn () => draftSiteText('ui.nav.hot', 'bg')))->toBe('ai_failed');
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
