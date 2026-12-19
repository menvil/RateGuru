<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotReviewSiteTextException;
use App\Models\SiteTextReview;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\SiteText;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\Gate;

/**
 * Review again: takes back the check of one line of the site's own text in
 * one language, so the line is Not reviewed again and is looked at once more —
 * by whoever checked it, or any other translator of the language. Nothing else
 * of the line changes. A line nobody had checked is left as it is.
 *
 * Whatever the browser sends is read here, as Looks right reads it: the key
 * has to name a line every language translates, the language one translated
 * into, and the line has to still read as the page showed it — so a check
 * made since, on a text a release changed, is never taken back unseen.
 */
final class ReopenSiteTextReviewAction
{
    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly LocaleManager $locales,
    ) {}

    /**
     * The line, as it is now, its check taken back.
     *
     * @throws CannotReviewSiteTextException
     */
    public function handle(User $actor, mixed $key, mixed $locale, mixed $fingerprint): SiteText
    {
        if (! Gate::forUser($actor)->allows('translate-content')) {
            throw CannotReviewSiteTextException::becauseUserIsNotAllowed();
        }

        if (! is_string($locale) || $locale === TranslationCatalogInspector::REFERENCE_LOCALE || ! $this->locales->isSupported($locale)) {
            throw CannotReviewSiteTextException::becauseLocaleIsNotATarget();
        }

        $text = $this->catalog->find($key, $locale);

        if ($text === null) {
            throw CannotReviewSiteTextException::becauseTheTextIsUnknown();
        }

        if (! is_string($fingerprint) || ! hash_equals($text->fingerprint(), $fingerprint)) {
            throw CannotReviewSiteTextException::becauseItChanged();
        }

        SiteTextReview::query()->where('locale', $locale)->where('key', $text->key)->delete();

        return $text;
    }
}
