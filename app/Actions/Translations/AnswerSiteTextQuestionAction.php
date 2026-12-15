<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Models\SiteTextNote;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Translations\SiteTextReviewNotifier;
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
    public function handle(User $actor, mixed $id, mixed $answer, mixed $keepAsNote = false): SiteTextSuggestion
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        $answer = is_string($answer) ? trim(str_replace("\r\n", "\n", $answer)) : '';

        if ($answer === '' || mb_strlen($answer) > self::LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseThereIsNoAnswer(self::LIMIT);
        }

        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

        return DB::transaction(function () use ($actor, $id, $answer, $keepAsNote): SiteTextSuggestion {
            $question = $id === null ? null : SiteTextSuggestion::query()->lockForUpdate()->find($id);

            if ($question === null) {
                throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
            }

            if ($question->kind !== SiteTextSuggestionKind::Question || $question->status !== SiteTextSuggestionStatus::Open) {
                throw CannotSuggestSiteTextChangeException::becauseItIsNotAQuestion();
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
                SiteTextNote::query()->updateOrCreate(['key' => $question->key], ['note' => $answer, 'updated_by' => $actor->id]);
            }

            return $question;
        });
    }
}
