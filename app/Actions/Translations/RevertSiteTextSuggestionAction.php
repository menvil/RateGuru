<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Queries\Translations\SiteTextSuggestionsQuery;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextProposal;
use App\Support\Translations\SiteTextReviewNotifier;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Revert: an administrator takes back a change that is on the site. Nothing
 * is undone in place — the change stays in History as it was — and a new,
 * reverse change is accepted instead: from the text the line reads now back
 * to what it read before, to be put in a batch and come with a release like
 * any other.
 *
 * Only while the line reads the change — a translation still translating the
 * English it did — and has no other change waiting or accepted, so the
 * reverse change is the line's one; and only as a text the line could be
 * now (SiteTextProposal). A change that added a
 * line the language lacked is not reverted here: a line is not taken out of a
 * catalog this way.
 */
final class RevertSiteTextSuggestionAction
{
    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextProposal $proposal,
        private readonly SiteTextReviewNotifier $notifier,
    ) {}

    /** @throws CannotSuggestSiteTextChangeException */
    public function handle(User $actor, mixed $id): SiteTextSuggestion
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

        return DB::transaction(function () use ($actor, $id): SiteTextSuggestion {
            $live = $id === null ? null : SiteTextSuggestion::query()->find($id);

            if ($live === null) {
                throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
            }

            // The line's changes in id order, as deciding locks them, then this one read again.
            SiteTextSuggestion::query()
                ->where('locale', $live->locale)
                ->where('key', $live->key)
                ->where('kind', $live->kind)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $live->refresh();

            if ($live->status !== SiteTextSuggestionStatus::Live || $live->accepted === null) {
                throw CannotSuggestSiteTextChangeException::becauseItIsNotOnTheSite();
            }

            if ($live->current === '') {
                throw CannotSuggestSiteTextChangeException::becauseItAddedTheLine();
            }

            $english = $live->kind === SiteTextSuggestionKind::English;
            $text = $this->catalog->find($live->key, $english ? (string) array_key_first(TranslationCenterPage::targets()) : $live->locale);

            // Still read as the change left it — and, for a translation, still translating the English it did.
            if ($text === null || ! $live->isOnTheSiteAsReviewed($text)) {
                throw CannotSuggestSiteTextChangeException::becauseItChanged();
            }

            // What it read before is held to what the line has to be now, as any accepted text is.
            $this->proposal->normalize($text, $live->kind, $english ? TranslationCatalogInspector::REFERENCE_LOCALE : $live->locale, $live->current);

            $busy = SiteTextSuggestion::query()
                ->where('locale', $live->locale)
                ->where('key', $live->key)
                ->where('kind', $live->kind)
                ->whereIn('status', [SiteTextSuggestionStatus::Open, SiteTextSuggestionStatus::Accepted])
                ->exists();

            if ($busy) {
                throw CannotSuggestSiteTextChangeException::becauseTheLineHasAChangeWaiting();
            }

            // Only the line's last change on the site is taken back: an earlier one reading the same, after the line
            // went elsewhere and came back, would put back what read before it, not before the last decision.
            if (SiteTextSuggestionsQuery::lastOnTheSite($live)?->id !== $live->id) {
                throw CannotSuggestSiteTextChangeException::becauseItChanged();
            }

            $reverse = SiteTextSuggestion::query()->create([
                'locale' => $live->locale,
                'key' => $live->key,
                'kind' => $live->kind,
                // What the release reads, exactly as it reads it — so the change back applies to that text.
                'current' => $english ? $text->english : (string) $text->translation,
                'english' => $english ? null : $text->english,
                'proposed' => $live->current,
                'accepted' => $live->current,
                'why' => 'Puts back what the line read before the change accepted on '.$live->decided_at?->format('j M Y').'.',
                'status' => SiteTextSuggestionStatus::Accepted,
                'author_id' => $actor->id,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            // Whoever suggested the change is told it is being taken back — while the change back stands.
            $this->notifier->tell($live, SiteTextReviewNotice::REVERTED, $actor->id, $reverse);

            return $reverse;
        });
    }
}
