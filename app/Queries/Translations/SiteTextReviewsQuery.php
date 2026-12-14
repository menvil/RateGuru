<?php

namespace App\Queries\Translations;

use App\Models\SiteTextReview;

/**
 * The checks of one language's site texts (site_text_reviews), with who made
 * each — what Translation Center's site texts show a whole language with.
 */
final class SiteTextReviewsQuery
{
    /**
     * Every check of the language, by the line's key, in one query.
     *
     * @return array<string, SiteTextReview>
     */
    public function forLocale(string $locale): array
    {
        return SiteTextReview::query()
            ->where('locale', $locale)
            ->with('reviewer:id,name')
            ->get()
            ->keyBy('key')
            ->all();
    }

    /** One line's check in one language, or null when it was never checked. */
    public function find(string $locale, string $key): ?SiteTextReview
    {
        return SiteTextReview::query()->where('locale', $locale)->where('key', $key)->with('reviewer:id,name')->first();
    }
}
