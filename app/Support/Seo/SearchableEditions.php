<?php

namespace App\Support\Seo;

use App\Actions\Languages\KeepEditionsInSearchAction;
use App\Models\EditionInSearch;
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
use Illuminate\Contracts\Cache\LockTimeoutException;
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
 * is worked out at most every ten minutes and kept in the cache: for its first
 * ten minutes a reading stands, and until it is an hour old a page that finds
 * it older still takes it, and has the next one worked out after its response
 * — one at a time, a refresh that dies giving up its lock after two minutes.
 * Missing altogether — the cache flushed by a deploy, the languages offered
 * changed, an hour without a page — it is worked out by one page while the
 * others wait a moment for it; one that waits longer goes by the editions the
 * last reading left in search (EditionInSearch) rather than read everything
 * too. A page asks the cache twice — the offering of languages it is in, and
 * that offering's reading — and nothing at all while Project settings has
 * language editions off. Offering or withdrawing a language begins a new
 * offering, which no earlier reading stands for (offeringChanged()); the
 * Languages page has its reading worked out after its response.
 */
final class SearchableEditions
{
    private const string CACHE_KEY = 'seo:editions-in-search';

    /** The offering of languages a reading belongs to: moved on each time one is offered or withdrawn. */
    private const string OFFERING_KEY = 'seo:editions-in-search:offering';

    /** Seconds a reading stands, and seconds after it was made that it is still taken while the next is worked out. */
    private const array STANDS_THEN_KEPT_UNTIL = [600, 3600];

    /** Seconds a reading may take before the lock it holds lapses, so one that dies blocks nobody for long. */
    private const int WORKING_OUT_SECONDS = 120;

    /** Seconds a page waits for another page's reading of a missing one before going by the last. */
    private const int WAIT_SECONDS = 3;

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

    /**
     * Worked out now, for the languages offered now, unless editions are off:
     * after the Languages page changes what is offered, so the first page
     * asking finds it read.
     */
    public function warm(): void
    {
        $this->read = [];
        app(KeepEditionsInSearchAction::class)->withdraw($this->candidates());
        $this->codes();
    }

    /**
     * A language was offered or withdrawn (UpdateProjectLocaleSettingsAction):
     * a new offering begins, which no reading of an earlier one stands for —
     * not even of the same languages, offered again — and a withdrawn
     * language's edition leaves search at once, to enter again only fully
     * translated. Whether the switch is on or off.
     */
    public function offeringChanged(): void
    {
        Cache::add(self::OFFERING_KEY, 0);
        Cache::increment(self::OFFERING_KEY);
        $this->read = [];
        app(KeepEditionsInSearchAction::class)->withdraw($this->candidates());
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
     * Kept by the offering it was read in and the languages it was read for,
     * so a language offered or withdrawn — or offered again — is read at once
     * rather than when the last reading runs out.
     *
     * @param  list<string>  $candidates
     */
    private function cacheKey(array $candidates): string
    {
        return self::CACHE_KEY.':'.((int) Cache::get(self::OFFERING_KEY, 0)).':'.implode(',', $candidates);
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function inSearch(array $candidates): array
    {
        $key = $this->cacheKey($candidates);

        return $this->read[$key] ??= array_values(array_intersect($this->reading($key, $candidates), $candidates));
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function reading(string $key, array $candidates): array
    {
        $read = fn (): array => Cache::flexible(
            $key,
            self::STANDS_THEN_KEPT_UNTIL,
            fn (): array => app(KeepEditionsInSearchAction::class)->handle($candidates, self::workOut($candidates), CarbonImmutable::now()),
            ['seconds' => self::WORKING_OUT_SECONDS],
        );

        if (Cache::has($key)) {
            return $read();
        }

        try {
            // One page works a missing reading out; one that waited takes what it kept, read again under the lock.
            return Cache::lock("{$key}:working-out", self::WORKING_OUT_SECONDS)->block(self::WAIT_SECONDS, $read);
        } catch (LockTimeoutException) {
            return EditionInSearch::amongThese($candidates);
        }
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
