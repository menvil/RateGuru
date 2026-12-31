<?php

namespace App\Queries\Translations;

use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\SiteTextSuggestionKind;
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
final class SiteTextSuggestionsQuery implements StablePaginationBoundary
{
    public const int PER_PAGE = 25;

    /** The Suggestions page's tabs, in order, and the statuses each lists. */
    public const array TABS = [
        'waiting' => [SiteTextSuggestionStatus::Open],
        'accepted' => [SiteTextSuggestionStatus::Accepted],
        'history' => [SiteTextSuggestionStatus::Live, SiteTextSuggestionStatus::Answered, SiteTextSuggestionStatus::Rejected, SiteTextSuggestionStatus::Withdrawn, SiteTextSuggestionStatus::Outdated, SiteTextSuggestionStatus::Superseded],
    ];

    /** How many wait to be decided, in every language. */
    public function waitingCount(): int
    {
        return SiteTextSuggestion::query()->where('status', SiteTextSuggestionStatus::Open)->count();
    }

    /**
     * How many suggestions for a language's translation of each line wait,
     * by the line's key — the ones the Suggestions page shows for that
     * language; the English's are under English there.
     *
     * @return array<string, int>
     */
    public function waitingOn(string $locale): array
    {
        return SiteTextSuggestion::query()
            ->where('locale', $locale)
            ->where('status', SiteTextSuggestionStatus::Open)
            ->pluck('key')
            ->countBy()
            ->all();
    }

    /**
     * The viewer's latest suggestion of each kind on each line of a language —
     * for its translation, and for its English — still theirs to see: waiting,
     * accepted, rejected, outdated or superseded, never one they withdrew. By
     * key, the translation's first.
     *
     * @return array<string, list<SiteTextSuggestion>>
     */
    public function latestOf(User $author, string $locale): array
    {
        $latest = SiteTextSuggestion::query()
            ->where('author_id', $author->id)
            ->whereIn('locale', [$locale, TranslationCatalogInspector::REFERENCE_LOCALE])
            ->where('status', '!=', SiteTextSuggestionStatus::Withdrawn)
            ->orderBy('id')
            ->get()
            ->keyBy(fn (SiteTextSuggestion $suggestion): string => $suggestion->key.'|'.$suggestion->kind->value);

        $byKey = [];

        foreach ($latest->sortBy(fn (SiteTextSuggestion $suggestion): int => $suggestion->kind === SiteTextSuggestionKind::English ? 1 : 0) as $suggestion) {
            $byKey[$suggestion->key][] = $suggestion;
        }

        return $byKey;
    }

    /**
     * Of the lines the suggestions given change, those with a change waiting
     * or accepted — which Revert leaves alone — each as line() names it.
     *
     * @param  iterable<SiteTextSuggestion>  $suggestions
     * @return list<string>
     */
    public function linesWithAChangeWaiting(iterable $suggestions): array
    {
        $keys = collect($suggestions)->map(fn (SiteTextSuggestion $suggestion): string => $suggestion->key)->unique()->values()->all();

        if ($keys === []) {
            return [];
        }

        return SiteTextSuggestion::query()
            ->whereIn('key', $keys)
            ->whereIn('status', [SiteTextSuggestionStatus::Open, SiteTextSuggestionStatus::Accepted])
            ->get(['locale', 'key', 'kind'])
            ->map(fn (SiteTextSuggestion $suggestion): string => self::line($suggestion))
            ->unique()
            ->values()
            ->all();
    }

    /** The line's last change to go on the site — the one the release reads now — by when it went there. */
    public static function lastOnTheSite(SiteTextSuggestion $suggestion): ?SiteTextSuggestion
    {
        return SiteTextSuggestion::query()
            ->where('locale', $suggestion->locale)
            ->where('key', $suggestion->key)
            ->where('kind', $suggestion->kind)
            ->where('status', SiteTextSuggestionStatus::Live)
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Of the Live suggestions given, those that are their line's last on the
     * site — which Revert may take back — by id.
     *
     * @param  iterable<SiteTextSuggestion>  $suggestions
     * @return list<int>
     */
    public function lastOnTheSiteOf(iterable $suggestions): array
    {
        $live = collect($suggestions)->filter(fn (SiteTextSuggestion $suggestion): bool => $suggestion->status === SiteTextSuggestionStatus::Live);

        if ($live->isEmpty()) {
            return [];
        }

        // Every Live change of the lines shown, latest first; the first of each line is its last on the site.
        return SiteTextSuggestion::query()
            ->whereIn('key', $live->pluck('key')->unique()->values()->all())
            ->where('status', SiteTextSuggestionStatus::Live)
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->get(['id', 'locale', 'key', 'kind'])
            ->unique(fn (SiteTextSuggestion $suggestion): string => self::line($suggestion))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /** A suggestion's line, in its language and of its kind: what two suggestions share when they change the same text. */
    public static function line(SiteTextSuggestion $suggestion): string
    {
        return "{$suggestion->locale}|{$suggestion->kind->value}|{$suggestion->key}";
    }

    /** How many accepted changes wait to be put in a batch, in the language named or in all. */
    public function unbatchedCount(string $locale = ''): int
    {
        return $this->narrowed('accepted', $locale)->whereNull('batch_id')->count();
    }

    /**
     * One tab, a page at a time, newest first, narrowed to one language — and one batch — when one is named.
     *
     * @return LengthAwarePaginator<int, SiteTextSuggestion>
     */
    public function paginate(string $tab, string $locale, int $page, ?int $batch = null): LengthAwarePaginator
    {
        return $this->narrowed($tab, $locale)
            // A batch is shown whole: what is on the site from it too.
            ->when($batch !== null, fn (Builder $query) => $query->where('batch_id', $batch)->orWhere(fn (Builder $live) => $live->where('batch_id', $batch)->where('status', SiteTextSuggestionStatus::Live)->when($locale !== '', fn (Builder $narrow) => $narrow->where('locale', $locale))))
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
