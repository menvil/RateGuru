<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextReviewNotifier;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * An administrator answers a translator's question about a line of the site's
 * own text; the translator reads the answer in the line's row. The answer can
 * be kept as the line's note too, for everyone who translates it, in every
 * language — replacing the note it had. The question is read again under a
 * lock before it is answered.
 */
final class AnswerSiteTextQuestionAction
{
    /** The longest an answer — and so a note — may be. */
    public const int LIMIT = SaveSiteTextNoteAction::LIMIT;

    /** @throws CannotSuggestSiteTextChangeException */
    /** $noteWas is the line's note as the answer form showed it ("" for none), kept only over that; null does not check. */
    public function handle(User $actor, mixed $id, mixed $answer, mixed $keepAsNote = false, mixed $noteWas = null): SiteTextSuggestion
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        $answer = is_string($answer) ? trim(str_replace("\r\n", "\n", $answer)) : '';

        if ($answer === '' || mb_strlen($answer) > self::LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseThereIsNoAnswer(self::LIMIT);
        }

        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

        return DB::transaction(function () use ($actor, $id, $answer, $keepAsNote, $noteWas): SiteTextSuggestion {
            $question = $id === null ? null : SiteTextSuggestion::query()->lockForUpdate()->find($id);

            if ($question === null) {
                throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
            }

            if ($question->kind !== SiteTextSuggestionKind::Question || $question->status !== SiteTextSuggestionStatus::Open) {
                throw CannotSuggestSiteTextChangeException::becauseItIsNotAQuestion();
            }

            // Kept as a note only on a line the release still has: a note on one it took out could never be
            // opened. A question about such a line is still answered, its answer not kept.
            if ($keepAsNote === true && app(SiteTextCatalog::class)->find($question->key, TranslationCatalogInspector::REFERENCE_LOCALE) === null) {
                throw CannotSuggestSiteTextChangeException::becauseTheTextIsUnknown();
            }

            $question->update([
                'status' => SiteTextSuggestionStatus::Answered,
                'answer' => $answer,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'closed_at' => now(),
            ]);

            app(SiteTextReviewNotifier::class)->tell($question, SiteTextReviewNotice::ANSWERED, $actor->id);

            if ($keepAsNote === true) {
                app(SaveSiteTextNoteAction::class)->writeOver($question->key, $answer, $actor->id, $noteWas);
            }

            return $question;
        });
    }
}
