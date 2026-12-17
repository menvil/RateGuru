<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Support\Translations\SiteTextCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Ask: whoever translates asks an administrator about a line of the site's
 * own text — what it means, where it shows — without proposing any text. The
 * question waits on the Suggestions page beside the suggested changes, as a
 * question, until it is answered (AnswerSiteTextQuestionAction); it changes
 * nothing. A new question from the same person about the same line in the
 * same language replaces their earlier one still waiting, as a suggestion
 * does.
 */
final class AskAboutSiteTextAction
{
    /** The longest a question may be. */
    public const int LIMIT = 500;

    public function __construct(private readonly SiteTextCatalog $catalog) {}

    /** @throws CannotSuggestSiteTextChangeException */
    public function handle(User $actor, mixed $key, mixed $locale, mixed $question, mixed $fingerprint): SiteTextSuggestion
    {
        if (! Gate::forUser($actor)->allows('translate-content')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        if (! is_string($locale) || ! array_key_exists($locale, TranslationCenterPage::targets())) {
            throw CannotSuggestSiteTextChangeException::becauseLocaleIsNotATarget();
        }

        $text = $this->catalog->find($key, $locale);

        if ($text === null) {
            throw CannotSuggestSiteTextChangeException::becauseTheTextIsUnknown();
        }

        if (! is_string($fingerprint) || ! hash_equals($text->fingerprint(), $fingerprint)) {
            throw CannotSuggestSiteTextChangeException::becauseItChanged();
        }

        $question = is_string($question) ? trim(str_replace("\r\n", "\n", $question)) : '';

        if ($question === '' || mb_strlen($question) > self::LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseThereIsNoQuestion(self::LIMIT);
        }

        return DB::transaction(function () use ($actor, $text, $locale, $question): SiteTextSuggestion {
            // One at a time from one person, as a suggestion is.
            User::query()->whereKey($actor->id)->lockForUpdate()->first();

            SiteTextSuggestion::query()
                ->where('author_id', $actor->id)
                ->where('locale', $locale)
                ->where('key', $text->key)
                ->where('kind', SiteTextSuggestionKind::Question)
                ->where('status', SiteTextSuggestionStatus::Open)
                ->update(['status' => SiteTextSuggestionStatus::Withdrawn, 'closed_at' => now()]);

            return SiteTextSuggestion::query()->create([
                'locale' => $locale,
                'key' => $text->key,
                'kind' => SiteTextSuggestionKind::Question,
                'current' => (string) $text->translation,
                'english' => $text->english,
                'proposed' => '',
                'why' => $question,
                'status' => SiteTextSuggestionStatus::Open,
                'author_id' => $actor->id,
            ]);
        });
    }
}
