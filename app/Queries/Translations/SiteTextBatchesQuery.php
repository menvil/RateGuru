<?php

namespace App\Queries\Translations;

use App\Contracts\Persistence\StablePaginationBoundary;
use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextBatch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The batches of accepted changes to the site's own text, as the Suggestions
 * page's Batches tab lists them: newest first, each with how many changes it
 * holds — and how many of them are on the site — and in which languages, narrowed to the batches holding a language's
 * changes when one is named. Read only.
 */
final class SiteTextBatchesQuery implements StablePaginationBoundary
{
    public const int PER_PAGE = 25;

    /** @return LengthAwarePaginator<int, SiteTextBatch> */
    public function paginate(string $locale, int $page): LengthAwarePaginator
    {
        return $this->narrowed($locale)
            ->with(['creator:id,name', 'suggestions' => fn ($query) => $query->select(['id', 'batch_id', 'locale', 'status'])->whereIn('status', [SiteTextSuggestionStatus::Accepted, SiteTextSuggestionStatus::Live])])
            // Batches made at the same moment keep their place across pages.
            ->orderByDesc('site_text_batches.created_at')
            ->orderByDesc('site_text_batches.id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
    }

    /** How many batches there are, or hold a language's changes. */
    public function count(string $locale = ''): int
    {
        return $this->narrowed($locale)->count();
    }

    /** @return Builder<SiteTextBatch> */
    private function narrowed(string $locale): Builder
    {
        return SiteTextBatch::query()
            ->when($locale !== '', fn (Builder $query) => $query->whereHas('suggestions', fn (Builder $suggestions) => $suggestions->where('locale', $locale)));
    }
}
