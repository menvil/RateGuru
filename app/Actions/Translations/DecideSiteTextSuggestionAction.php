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
 * What can become of a suggested change to the site's own text: an
 * administrator accepts it — as proposed, or edited — rejects it with a reason
 * the translator reads, or takes an acceptance back; its author withdraws it
 * while it waits. Nothing on the site changes either way: an accepted change
 * waits for a release.
 *
 * Each decision is made on the suggestion's row read again under a lock, so
 * two decisions at once do not both land. A suggestion is accepted only while
 * the line still reads as when it was suggested — a release that changed it
 * first makes the suggestion outdated — and only as a text the line could be
 * (SiteTextProposal). Accepting one closes the others still waiting for the
 * same line, as superseded.
 */
final class DecideSiteTextSuggestionAction
{
    /** The longest a reason for rejecting may be. */
    public const int REASON_LIMIT = 500;

    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextProposal $proposal,
    ) {}

    /** @throws CannotSuggestSiteTextChangeException */
    public function accept(User $actor, mixed $id, mixed $edited = null): SiteTextSuggestion
    {
        $this->mayDecide($actor);

        // Outdated is kept, so it is returned rather than thrown: a throw would roll it back.
        $accepted = DB::transaction(function () use ($actor, $id, $edited): ?SiteTextSuggestion {
            $suggestion = $this->open($id);
            $text = $this->catalog->find($suggestion->key, $suggestion->locale === TranslationCatalogInspector::REFERENCE_LOCALE ? $this->anyTarget() : $suggestion->locale);
            $current = $text === null ? null : ($suggestion->kind === SiteTextSuggestionKind::English ? $text->english : (string) $text->translation);

            if ($text === null || $current !== $suggestion->current) {
                $suggestion->update(['status' => SiteTextSuggestionStatus::Outdated, 'closed_at' => now()]);

                return null;
            }

            $locale = $suggestion->kind === SiteTextSuggestionKind::English ? TranslationCatalogInspector::REFERENCE_LOCALE : $suggestion->locale;
            $accepted = $this->proposal->normalize($text, $suggestion->kind, $locale, is_string($edited) || is_array($edited) ? $edited : $suggestion->proposed);

            $suggestion->update([
                'status' => SiteTextSuggestionStatus::Accepted,
                'accepted' => $accepted,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            SiteTextSuggestion::query()
                ->whereKeyNot($suggestion->id)
                ->where('locale', $suggestion->locale)
                ->where('key', $suggestion->key)
                ->where('kind', $suggestion->kind)
                ->where('status', SiteTextSuggestionStatus::Open)
                ->update(['status' => SiteTextSuggestionStatus::Superseded, 'reason' => 'Another suggestion for this line was accepted.', 'closed_at' => now()]);

            return $suggestion->refresh();
        });

        return $accepted ?? throw CannotSuggestSiteTextChangeException::becauseItChanged();
    }

    /** @throws CannotSuggestSiteTextChangeException */
    public function reject(User $actor, mixed $id, mixed $reason): SiteTextSuggestion
    {
        $this->mayDecide($actor);
        $reason = is_string($reason) ? trim($reason) : '';

        if ($reason === '') {
            throw CannotSuggestSiteTextChangeException::becauseThereIsNoReason();
        }

        return DB::transaction(function () use ($actor, $id, $reason): SiteTextSuggestion {
            $suggestion = $this->open($id);
            $suggestion->update([
                'status' => SiteTextSuggestionStatus::Rejected,
                'reason' => mb_substr($reason, 0, self::REASON_LIMIT),
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'closed_at' => now(),
            ]);

            return $suggestion;
        });
    }

    /** Undo accept: an accepted suggestion waits again, as if never decided. */
    public function reopen(User $actor, mixed $id): SiteTextSuggestion
    {
        $this->mayDecide($actor);

        return DB::transaction(function () use ($id): SiteTextSuggestion {
            $suggestion = $this->locked($id);

            if ($suggestion->status !== SiteTextSuggestionStatus::Accepted) {
                throw CannotSuggestSiteTextChangeException::becauseItWasDecided();
            }

            $suggestion->update(['status' => SiteTextSuggestionStatus::Open, 'accepted' => null, 'decided_by' => null, 'decided_at' => null]);

            return $suggestion;
        });
    }

    /** Its author takes a suggestion back while it waits. */
    public function withdraw(User $actor, mixed $id): SiteTextSuggestion
    {
        return DB::transaction(function () use ($actor, $id): SiteTextSuggestion {
            $suggestion = $this->open($id);

            if ($suggestion->author_id !== $actor->id) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $suggestion->update(['status' => SiteTextSuggestionStatus::Withdrawn, 'closed_at' => now()]);

            return $suggestion;
        });
    }

    /** Deciding is an administrator's: the one who answers for what the site says. */
    private function mayDecide(User $actor): void
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }
    }

    private function open(mixed $id): SiteTextSuggestion
    {
        $suggestion = $this->locked($id);

        if ($suggestion->status !== SiteTextSuggestionStatus::Open) {
            throw CannotSuggestSiteTextChangeException::becauseItWasDecided();
        }

        return $suggestion;
    }

    private function locked(mixed $id): SiteTextSuggestion
    {
        $suggestion = is_int($id) || (is_string($id) && ctype_digit($id))
            ? SiteTextSuggestion::query()->lockForUpdate()->find((int) $id)
            : null;

        return $suggestion ?? throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
    }

    /** A language every line is read through when only its English matters: the English is the same in all. */
    private function anyTarget(): string
    {
        return (string) array_key_first(TranslationCenterPage::targets());
    }
}
