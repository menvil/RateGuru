<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotReviewSiteTextException;
use App\Models\SiteTextReview;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Looks right: records that a translator — or an administrator — checked one
 * line of the site's own text in one language, on the English and the text
 * the page showed them. The check replaces any earlier one of the same line,
 * so a line has one, the latest.
 *
 * Whatever the browser sends is read here: the key has to name a line every
 * language translates, the language one translated into, and the line has to
 * still read as the page showed it (SiteText::fingerprint()) — a release that
 * changed it since is refused, so a check is never recorded on a text nobody
 * saw. A line the language has not got has nothing in it to check.
 */
final class MarkSiteTextReviewedAction
{
    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly LocaleManager $locales,
    ) {}

    /**
     * @throws CannotReviewSiteTextException
     */
    public function handle(User $actor, mixed $key, mixed $locale, mixed $fingerprint): SiteTextReview
    {
        if (! Gate::forUser($actor)->allows('translate-content')) {
            throw CannotReviewSiteTextException::becauseUserIsNotAllowed();
        }

        // An installed language, never English: English is what every language is checked against.
        if (! is_string($locale) || $locale === TranslationCatalogInspector::REFERENCE_LOCALE || ! $this->locales->isSupported($locale)) {
            throw CannotReviewSiteTextException::becauseLocaleIsNotATarget();
        }

        $text = $this->catalog->find($key, $locale);

        if ($text === null) {
            throw CannotReviewSiteTextException::becauseTheTextIsUnknown();
        }

        if ($text->isMissing()) {
            throw CannotReviewSiteTextException::becauseTheLanguageLacksIt();
        }

        if (! is_string($fingerprint) || ! hash_equals($text->fingerprint(), $fingerprint)) {
            throw CannotReviewSiteTextException::becauseItChanged();
        }

        // One statement, so two checks of the same line at once both land, the later one kept — each with
        // an id of its own, so one made again within the same second is still told apart (SiteTextReview::stamp()).
        $now = now();
        SiteTextReview::query()->upsert(
            [['locale' => $locale, 'key' => $text->key, 'english' => $text->english, 'translation' => (string) $text->translation, 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'check_id' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now]],
            ['locale', 'key'],
            ['english', 'translation', 'reviewed_by', 'reviewed_at', 'check_id', 'updated_at'],
        );

        return SiteTextReview::query()->where('locale', $locale)->where('key', $text->key)->with('reviewer:id,name')->firstOrFail();
    }
}
