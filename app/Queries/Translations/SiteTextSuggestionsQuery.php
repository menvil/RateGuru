<?php

namespace App\Queries\Translations;

use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The suggested changes to the site's own text, read for the two places that
 * show them: a language's site texts — how many wait on each line, and what
 * became of the viewer's own — and the administrator's Suggestions page,
 * tab by tab, a page at a time.
 */
final class SiteTextSuggestionsQuery
{
    public const int PER_PAGE = 25;

    /** The Suggestions page's tabs, in order, and the statuses each lists. */
    public const array TABS = [
        'waiting' => [SiteTextSuggestionStatus::Open],
        'accepted' => [SiteTextSuggestionStatus::Accepted],
        'history' => [SiteTextSuggestionStatus::Rejected, SiteTextSuggestionStatus::Withdrawn, SiteTextSuggestionStatus::Outdated, SiteTextSuggestionStatus::Superseded],
    ];

    /**
     * How many suggestions wait on each line of a language — its translation,
     * and its English, which every language shares — by the line's key.
     *
     * @return array<string, int>
     */
    public function waitingOn(string $locale): array
    {
        return SiteTextSuggestion::query()
            ->whereIn('locale', [$locale, TranslationCatalogInspector::REFERENCE_LOCALE])
            ->where('status', SiteTextSuggestionStatus::Open)
            ->pluck('key')
            ->countBy()
            ->all();
    }

    /**
     * The viewer's latest suggestion on each line of a language, its English
     * ones included, that is still theirs to see: waiting, accepted,
     * rejected, outdated or superseded — never one they withdrew. By key.
     *
     * @return array<string, SiteTextSuggestion>
     */
    public function latestOf(User $author, string $locale): array
    {
        return SiteTextSuggestion::query()
            ->where('author_id', $author->id)
            ->whereIn('locale', [$locale, TranslationCatalogInspector::REFERENCE_LOCALE])
            ->where('status', '!=', SiteTextSuggestionStatus::Withdrawn)
            ->orderBy('id')
            ->get()
            ->keyBy('key')
            ->all();
    }

    /** One tab, a page at a time, newest first, narrowed to one language when one is named. */
    public function paginate(string $tab, string $locale, int $page): LengthAwarePaginator
    {
        return $this->narrowed($tab, $locale)
            ->with(['author:id,name', 'decider:id,name'])
            // Suggestions made at the same moment keep their place across pages.
            ->orderByDesc('site_text_suggestions.created_at')
            ->orderByDesc('site_text_suggestions.id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
    }

    /**
     * How many suggestions each tab lists, in the language named or in all.
     *
     * @return array<string, int>
     */
    public function counts(string $locale = ''): array
    {
        return array_map(fn (string $tab): int => $this->narrowed($tab, $locale)->count(), array_combine(array_keys(self::TABS), array_keys(self::TABS)));
    }

    /** @return Builder<SiteTextSuggestion> */
    private function narrowed(string $tab, string $locale): Builder
    {
        return SiteTextSuggestion::query()
            ->whereIn('status', self::TABS[$tab] ?? self::TABS['waiting'])
            ->when($locale !== '', fn (Builder $query) => $query->where('locale', $locale));
    }
}
