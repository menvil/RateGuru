<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextProposal;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Suggest change: a translator — or an administrator — proposes a new text
 * for one line of the site's own text, its translation into the language on
 * the page or its English, and says why. The suggestion waits for an
 * administrator; nothing on the site changes, as these lines change only with
 * a release.
 *
 * Whatever the browser sends is read here: the line, the language and the
 * kind have to be ones there are, the line has to read as the page showed it
 * (SiteText::fingerprint()), and the text has to be one the line could be
 * (SiteTextProposal). A new suggestion of the same kind for the same line
 * from the same person replaces their earlier one still waiting.
 */
final class SuggestSiteTextChangeAction
{
    /** The longest a reason may be. */
    public const int WHY_LIMIT = 500;

    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextProposal $proposal,
    ) {}

    /**
     * @throws CannotSuggestSiteTextChangeException
     */
    public function handle(User $actor, mixed $key, mixed $locale, mixed $kind, mixed $proposed, mixed $why, mixed $fingerprint, mixed $fromAi = false): SiteTextSuggestion
    {
        if (! Gate::forUser($actor)->allows('translate-content')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        if (! is_string($locale) || ! array_key_exists($locale, TranslationCenterPage::targets())) {
            throw CannotSuggestSiteTextChangeException::becauseLocaleIsNotATarget();
        }

        $kind = is_string($kind) ? SiteTextSuggestionKind::tryFrom($kind) : null;
        // A question is asked (AskAboutSiteTextAction), never suggested as a change.
        $kind = $kind === SiteTextSuggestionKind::Question ? null : $kind;
        $text = $kind === null ? null : $this->catalog->find($key, $locale);

        if ($kind === null || $text === null) {
            throw CannotSuggestSiteTextChangeException::becauseTheTextIsUnknown();
        }

        if (! is_string($fingerprint) || ! hash_equals($text->fingerprint(), $fingerprint)) {
            throw CannotSuggestSiteTextChangeException::becauseItChanged();
        }

        $line = $this->proposal->normalize($text, $kind, $locale, $proposed);
        $why = is_string($why) ? trim($why) : '';
        $changed = $kind === SiteTextSuggestionKind::English ? TranslationCatalogInspector::REFERENCE_LOCALE : $locale;

        // Only a translation is drafted by the AI.
        $fromAi = $fromAi === true && $kind === SiteTextSuggestionKind::Translation;

        return DB::transaction(function () use ($actor, $text, $kind, $line, $why, $changed, $fromAi): SiteTextSuggestion {
            // One suggestion at a time from one person, so a second sent at once — another tab, a
            // retry — replaces the first instead of both waiting.
            User::query()->whereKey($actor->id)->lockForUpdate()->first();

            SiteTextSuggestion::query()
                ->where('author_id', $actor->id)
                ->where('locale', $changed)
                ->where('key', $text->key)
                ->where('kind', $kind)
                ->where('status', SiteTextSuggestionStatus::Open)
                ->update(['status' => SiteTextSuggestionStatus::Withdrawn, 'closed_at' => now()]);

            return SiteTextSuggestion::query()->create([
                'locale' => $changed,
                'key' => $text->key,
                'kind' => $kind,
                'current' => $kind === SiteTextSuggestionKind::English ? $text->english : (string) $text->translation,
                // The English a translation translates, so a release changing it tells the suggestion outdated.
                'english' => $kind === SiteTextSuggestionKind::English ? null : $text->english,
                'proposed' => $line,
                'why' => $why === '' ? null : mb_substr($why, 0, self::WHY_LIMIT),
                'from_ai' => $fromAi,
                'status' => SiteTextSuggestionStatus::Open,
                'author_id' => $actor->id,
            ]);
        });
    }
}
