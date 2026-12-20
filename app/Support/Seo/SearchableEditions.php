<?php

namespace App\Support\Seo;

use App\Actions\Languages\KeepEditionsInSearchAction;
use App\Models\SiteTextReview;
use App\Queries\Translations\OutdatedProjectTranslationsQuery;
use App\Queries\Translations\SiteTextReviewsQuery;
use App\Support\Locale\LanguagePrefix;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationCompleteness;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextReviewStatus;
use App\Support\Translations\TranslationCatalogInspector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * The language editions offered to search engines
 * (docs/architecture/language-editions.md, "Search"): an edition enters
 * search once its language is fully translated, and once in, leaves only
 * after its language has been short of that for the grace period without a
 * break (KeepEditionsInSearchAction) — an English text changed takes every
 * edition short of it for as long as its translations take, and search
 * engines would otherwise see every edition's noindex, alternates and posts'
 * canonicals come and go with it. An edition not offered is still served,
 * but asks to be left out of the index (Indexing), names the plain address as
 * its canonical, and is in no sitemap and no hreflang.
 *
 * Fully translated is what the admin's translation screens measure, every
 * part of it:
 *
 *  - the application's catalogs complete, as the Languages page holds them
 *    (TranslationCatalogInspector);
 *  - the project's content, every text it shows, translated
 *    (ProjectTranslationCompleteness) and none of it made from English it no
 *    longer has — Translation Center's Needs update
 *    (OutdatedProjectTranslationsQuery);
 *  - every site text there, and none left as it was when its check was made
 *    while its English moved on (SiteTextReviewStatus). A line never checked
 *    passes: it is translated, and nothing says it is out of date.
 *
 * Reading all that takes the whole project's content and every catalog, so it
 * is worked out at most every ten minutes and kept in the cache; for the next
 * hour a page reads the last result, and it is worked out again after that
 * page's response. A page asks the cache once, and nothing at all while
 * Project settings has language editions off.
 */
final class SearchableEditions
{
    private const string CACHE_KEY = 'seo:editions-in-search';

    /** Seconds a reading stands, then seconds more it is used while the next is worked out after a response. */
    private const array FRESH_THEN_STALE = [600, 3600];

    /** @var array<string, list<string>> the languages fully translated, by the candidates they were read for */
    private array $read = [];

    public function __construct(
        private readonly LanguagePrefix $prefix,
        private readonly LocaleManager $locales,
    ) {}

    /**
     * The editions search engines are offered, in config order: of the
     * languages with an edition (LanguagePrefix::hasEdition()), those that
     * entered search fully translated and have not left it.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        if (! $this->prefix->switchedOn()) {
            return [];
        }

        $candidates = $this->candidates();

        if ($candidates === []) {
            return [];
        }

        return array_values(array_intersect($candidates, $this->inSearch($candidates)));
    }

    public function passes(string $locale): bool
    {
        return in_array($locale, $this->codes(), true);
    }

    /** Worked out again on the next ask: what a test, or a change that should show at once, wants. */
    public function forget(): void
    {
        $this->read = [];
        Cache::forget($this->cacheKey($this->candidates()));
    }

    /** @return list<string> the offered languages besides the default, in config order */
    private function candidates(): array
    {
        return array_values(array_filter($this->locales->enabledCodes(), fn (string $locale): bool => ! $this->locales->isDefault($locale)));
    }

    /**
     * Kept by the languages it was read for, so a language offered or
     * withdrawn is read at once rather than when the last reading runs out.
     *
     * @param  list<string>  $candidates
     */
    private function cacheKey(array $candidates): string
    {
        return self::CACHE_KEY.':'.implode(',', $candidates);
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function inSearch(array $candidates): array
    {
        $key = $this->cacheKey($candidates);

        return $this->read[$key] ??= array_values(array_intersect(
            Cache::flexible($key, self::FRESH_THEN_STALE, fn (): array => app(KeepEditionsInSearchAction::class)->handle($candidates, self::workOut($candidates), CarbonImmutable::now())),
            $candidates,
        ));
    }

    /**
     * The candidates fully translated, worked out from everything the
     * translation screens read.
     *
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private static function workOut(array $candidates): array
    {
        $catalogs = app(TranslationCatalogInspector::class);
        $units = app(ProjectTranslationCatalog::class)->units();
        $content = app(ProjectTranslationCompleteness::class)->reportsFor($units, $candidates);
        $outdated = app(OutdatedProjectTranslationsQuery::class)->counts($units, $candidates);
        $siteTexts = app(SiteTextCatalog::class);
        $checks = app(SiteTextReviewsQuery::class);

        return array_values(array_filter($candidates, function (string $locale) use ($catalogs, $content, $outdated, $siteTexts, $checks): bool {
            if (! $catalogs->inspect($locale)->isComplete() || ! $content[$locale]->isComplete() || $outdated[$locale] > 0) {
                return false;
            }

            $reviews = $checks->forLocale($locale);

            foreach ($siteTexts->texts($locale) as $text) {
                if ($text->isMissing() || self::leftBehind($text, $reviews[$text->key] ?? null)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** A site text checked once and left as it was, while its English moved on since. */
    private static function leftBehind(SiteText $text, ?SiteTextReview $review): bool
    {
        if ($review === null) {
            return false;
        }

        $status = SiteTextReviewStatus::of($text, $review);

        return $status->englishChanged && ! $status->translationChanged;
    }
}
