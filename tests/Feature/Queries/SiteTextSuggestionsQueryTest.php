<?php

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Queries\Translations\SiteTextSuggestionsQuery;

/**
 * The suggested changes to the site's own text, as a language's site texts
 * and the Suggestions page read them: tab by tab, a page at a time, without a
 * row moving from one page to the next.
 */

/** @return list<int> */
function siteTextSuggestionsPage(string $tab = 'waiting', string $locale = '', int $page = 1): array
{
    return app(SiteTextSuggestionsQuery::class)->paginate($tab, $locale, $page)->pluck('id')->all();
}

it('lists each tab its own suggestions, in one language or in all', function () {
    $open = SiteTextSuggestion::factory()->create();
    $english = SiteTextSuggestion::factory()->create(['locale' => 'en', 'kind' => SiteTextSuggestionKind::English]);
    $accepted = SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Accepted]);
    $closed = collect(SiteTextSuggestionStatus::cases())
        ->filter(fn (SiteTextSuggestionStatus $status): bool => $status->isClosed())
        ->map(fn (SiteTextSuggestionStatus $status): int => SiteTextSuggestion::factory()->create(['status' => $status, 'locale' => 'uk'])->id);

    expect(siteTextSuggestionsPage())->toEqualCanonicalizing([$open->id, $english->id])
        ->and(siteTextSuggestionsPage(locale: 'bg'))->toBe([$open->id])
        ->and(siteTextSuggestionsPage('accepted'))->toBe([$accepted->id])
        ->and(siteTextSuggestionsPage('history'))->toEqualCanonicalizing($closed->values()->all())
        ->and(app(SiteTextSuggestionsQuery::class)->counts())->toBe(['waiting' => 2, 'accepted' => 1, 'history' => 4])
        ->and(app(SiteTextSuggestionsQuery::class)->counts('uk'))->toBe(['waiting' => 0, 'accepted' => 0, 'history' => 4]);
});

it('keeps suggestions made at the same moment in their place across pages', function () {
    $suggestions = SiteTextSuggestion::factory()->count(SiteTextSuggestionsQuery::PER_PAGE + 5)->create(['created_at' => now()->subHour()->startOfSecond()]);
    $expected = $suggestions->pluck('id')->sortDesc()->values()->all();

    $first = siteTextSuggestionsPage();
    $second = siteTextSuggestionsPage(page: 2);

    expect($first)->toHaveCount(SiteTextSuggestionsQuery::PER_PAGE)
        ->and(array_intersect($first, $second))->toBe([])
        ->and([...$first, ...$second])->toBe($expected);
});

it('counts what waits on each line of a language: its translation, as the Suggestions page lists it for the language', function () {
    SiteTextSuggestion::factory()->count(2)->create();
    SiteTextSuggestion::factory()->create(['locale' => 'en', 'kind' => SiteTextSuggestionKind::English]);
    SiteTextSuggestion::factory()->create(['key' => 'ui.nav.new']);
    SiteTextSuggestion::factory()->create(['locale' => 'uk']);
    SiteTextSuggestion::factory()->create(['status' => SiteTextSuggestionStatus::Rejected]);

    expect(app(SiteTextSuggestionsQuery::class)->waitingOn('bg'))->toBe(['ui.nav.hot' => 2, 'ui.nav.new' => 1])
        ->and(app(SiteTextSuggestionsQuery::class)->waitingCount())->toBe(5);
});

it('gives each line the viewer\'s latest suggestion of each kind still theirs to see, never a withdrawn one', function () {
    $author = User::factory()->translator()->create();
    $english = SiteTextSuggestion::factory()->create(['author_id' => $author->id, 'locale' => 'en', 'kind' => SiteTextSuggestionKind::English, 'current' => 'Hot', 'english' => null]);
    SiteTextSuggestion::factory()->create(['author_id' => $author->id, 'status' => SiteTextSuggestionStatus::Rejected, 'reason' => 'No']);
    $latest = SiteTextSuggestion::factory()->create(['author_id' => $author->id]);
    SiteTextSuggestion::factory()->create(['author_id' => $author->id, 'key' => 'ui.nav.new', 'status' => SiteTextSuggestionStatus::Withdrawn]);
    SiteTextSuggestion::factory()->create(['key' => 'ui.nav.top']);

    // The translation's first, then the English's — one of each, though the English came first.
    expect(array_map(fn (array $suggestions): array => array_map(fn (SiteTextSuggestion $suggestion): int => $suggestion->id, $suggestions), app(SiteTextSuggestionsQuery::class)->latestOf($author, 'bg')))
        ->toBe(['ui.nav.hot' => [$latest->id, $english->id]]);
});
