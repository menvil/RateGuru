<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextProposal;
use App\Support\Translations\SiteTextReviewNotifier;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What can become of a suggested change to the site's own text: an
 * administrator accepts it — as proposed, or edited — rejects it with a reason
 * the translator reads, or takes an acceptance back; its author withdraws it
 * while it waits. Nothing on the site changes either way: an accepted change
 * waits for a release.
 *
 * A line has one accepted change at most. Each decision locks every waiting
 * and accepted suggestion for the line, in id order — so two decisions on one
 * line, made at once, wait for each other instead of crossing — then reads the
 * one decided again. Accepting closes the line's others, an earlier accepted
 * one included, as superseded by it; taking it back opens them again. A
 * suggestion is accepted only while the line reads as when it was suggested
 * (SiteTextSuggestion::isOutdatedFor()) — one a release changed first is
 * closed as outdated — and only as a text the line could be
 * (SiteTextProposal).
 *
 * An accepted change put in a batch may have been handed over already, so
 * while it is in one it is not taken back, nor closed by accepting another for
 * its line: it is taken out of the batch first (BatchSiteTextSuggestionsAction).
 */
final class DecideSiteTextSuggestionAction
{
    /** The longest a reason for rejecting may be. */
    public const int REASON_LIMIT = 500;

    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextProposal $proposal,
        private readonly SiteTextReviewNotifier $notifier,
    ) {}

    /** @throws CannotSuggestSiteTextChangeException */
    public function accept(User $actor, mixed $id, mixed $edited = null): SiteTextSuggestion
    {
        $this->mayDecide($actor);

        // Outdated is kept, so it is returned rather than thrown: a throw would roll it back.
        $accepted = DB::transaction(function () use ($actor, $id, $edited): ?SiteTextSuggestion {
            [$suggestion, $line] = $this->lockedLine($id);
            $this->mustWait($suggestion);
            $this->mustBeAChange($suggestion);

            $english = $suggestion->kind === SiteTextSuggestionKind::English;
            $text = $this->catalog->find($suggestion->key, $english ? $this->anyTarget() : $suggestion->locale);

            if ($text === null || $suggestion->isOutdatedFor($text)) {
                $suggestion->update(['status' => SiteTextSuggestionStatus::Outdated, 'closed_at' => now()]);

                return null;
            }

            $batched = $line->first(fn (SiteTextSuggestion $other): bool => $other->status === SiteTextSuggestionStatus::Accepted && $other->batch_id !== null);

            if ($batched !== null) {
                throw CannotSuggestSiteTextChangeException::becauseTheLineIsInABatch((int) $batched->batch_id);
            }

            $accepted = $this->proposal->normalize($text, $suggestion->kind, $english ? TranslationCatalogInspector::REFERENCE_LOCALE : $suggestion->locale, is_string($edited) || is_array($edited) ? $edited : $suggestion->proposed);

            $suggestion->update(['status' => SiteTextSuggestionStatus::Accepted, 'accepted' => $accepted, 'decided_by' => $actor->id, 'decided_at' => now()]);
            $this->notifier->tell($suggestion, SiteTextReviewNotice::ACCEPTED, $actor->id);

            $others = $line->where('id', '!=', $suggestion->id);

            // An acceptance its author was told of is no longer one: they are told it was replaced. A change back
            // replaced puts nothing back, so the revert it told of is taken back too.
            $others->where('status', SiteTextSuggestionStatus::Accepted)->each(function (SiteTextSuggestion $other) use ($actor, $suggestion): void {
                $this->notifier->tell($other, SiteTextReviewNotice::REPLACED, $actor->id, $suggestion);
                $this->notifier->retractRevertBy($other);
            });

            // The line's others, locked above, closed in one write.
            SiteTextSuggestion::query()
                ->whereKey($others->pluck('id')->all())
                ->update(['status' => SiteTextSuggestionStatus::Superseded, 'reason' => 'Another suggestion for this line was accepted.', 'superseded_by' => $suggestion->id, 'closed_at' => now()]);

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

        // Said whole or sent back: a reason cut short is not the one written.
        if (mb_strlen($reason) > self::REASON_LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseTheReasonIsTooLong(self::REASON_LIMIT);
        }

        return DB::transaction(function () use ($actor, $id, $reason): SiteTextSuggestion {
            [$suggestion] = $this->lockedLine($id);
            $this->mustWait($suggestion);
            $this->mustBeAChange($suggestion);

            $suggestion->update([
                'status' => SiteTextSuggestionStatus::Rejected,
                'reason' => $reason,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'closed_at' => now(),
            ]);
            $this->notifier->tell($suggestion, SiteTextReviewNotice::REJECTED, $actor->id);

            return $suggestion;
        });
    }

    /** Undo accept: an accepted suggestion waits again, as if never decided, and so do those its acceptance closed. */
    public function reopen(User $actor, mixed $id): SiteTextSuggestion
    {
        $this->mayDecide($actor);

        return DB::transaction(function () use ($id): SiteTextSuggestion {
            // Every change to the line, the ones it reopens among them, in id order before anything is read
            // for the decision — as Revert takes them — so the two never wait on each other.
            $this->lockWholeLine($id);
            [$suggestion] = $this->lockedLine($id);

            if ($suggestion->status !== SiteTextSuggestionStatus::Accepted) {
                throw CannotSuggestSiteTextChangeException::becauseItWasDecided();
            }

            if ($suggestion->batch_id !== null) {
                throw CannotSuggestSiteTextChangeException::becauseItIsInABatch($suggestion->batch_id);
            }

            // A release brought it, as reviewed, before the hourly settling said so: it is reverted, not taken
            // back. One the release reads over English changed since was never settled, and comes back for review.
            $english = $suggestion->kind === SiteTextSuggestionKind::English;

            if ($suggestion->isOnTheSiteAsReviewed($this->catalog->find($suggestion->key, $english ? $this->anyTarget() : $suggestion->locale))) {
                throw CannotSuggestSiteTextChangeException::becauseItIsOnTheSiteAlready();
            }

            $suggestion->update(['status' => SiteTextSuggestionStatus::Open, 'accepted' => null, 'decided_by' => null, 'decided_at' => null]);
            // Its author was told it was accepted; that is no longer so. A change back undone: the revert it told of neither.
            $this->notifier->retract($suggestion, SiteTextReviewNotice::ACCEPTED);
            $this->notifier->retractRevertBy($suggestion);

            // Those its acceptance closed wait again, undecided — an acceptance of their own, edited, forgotten too.
            // Locked as a notice's delivery locks them, so one on its way either lands first and goes here, or
            // finds them open again and is not written.
            $restored = SiteTextSuggestion::query()
                ->where('superseded_by', $suggestion->id)
                ->where('status', SiteTextSuggestionStatus::Superseded)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // What their authors were told of them — accepted, then replaced — is no longer so: they wait again.
            $this->notifier->retractAll(array_values(array_map(intval(...), $restored->modelKeys())), [SiteTextReviewNotice::ACCEPTED, SiteTextReviewNotice::REPLACED]);

            SiteTextSuggestion::query()
                ->whereKey($restored->modelKeys())
                ->update(['status' => SiteTextSuggestionStatus::Open, 'reason' => null, 'superseded_by' => null, 'closed_at' => null, 'accepted' => null, 'decided_by' => null, 'decided_at' => null]);

            $this->oneWaitingPerAuthor($suggestion);

            return $suggestion->refresh();
        });
    }

    /** Its author takes a suggestion back while it waits, as long as they still translate. */
    public function withdraw(User $actor, mixed $id): SiteTextSuggestion
    {
        if (! Gate::forUser($actor)->allows('translate-content')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        return DB::transaction(function () use ($actor, $id): SiteTextSuggestion {
            [$suggestion] = $this->lockedLine($id);
            $this->mustWait($suggestion);

            if ($suggestion->author_id !== $actor->id) {
                throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
            }

            $suggestion->update(['status' => SiteTextSuggestionStatus::Withdrawn, 'closed_at' => now()]);

            return $suggestion;
        });
    }

    /**
     * Each author keeps one suggestion waiting on a line, as suggesting does:
     * waiting again, an older one of theirs gives way to the newer one they
     * sent meanwhile, as withdrawn.
     */
    private function oneWaitingPerAuthor(SiteTextSuggestion $suggestion): void
    {
        $waiting = SiteTextSuggestion::query()
            ->where('locale', $suggestion->locale)
            ->where('key', $suggestion->key)
            ->where('kind', $suggestion->kind)
            ->where('status', SiteTextSuggestionStatus::Open)
            ->whereNotNull('author_id')
            ->orderByDesc('id')
            ->get(['id', 'author_id']);

        $older = $waiting->groupBy('author_id')->flatMap(fn ($theirs) => $theirs->slice(1)->pluck('id'))->all();

        if ($older !== []) {
            SiteTextSuggestion::query()->whereKey($older)->update(['status' => SiteTextSuggestionStatus::Withdrawn, 'closed_at' => now()]);
        }
    }

    /** Deciding is an administrator's: the one who answers for what the site says. */
    private function mayDecide(User $actor): void
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }
    }

    private function mustWait(SiteTextSuggestion $suggestion): void
    {
        if ($suggestion->status !== SiteTextSuggestionStatus::Open) {
            throw CannotSuggestSiteTextChangeException::becauseItWasDecided();
        }
    }

    /** A question is answered (AnswerSiteTextQuestionAction), never accepted, rejected or taken back. */
    private function mustBeAChange(SiteTextSuggestion $suggestion): void
    {
        if ($suggestion->kind === SiteTextSuggestionKind::Question) {
            throw CannotSuggestSiteTextChangeException::becauseItIsAQuestion();
        }
    }

    /** Locks every change to the suggestion's line, whatever became of it, in id order. */
    private function lockWholeLine(mixed $id): void
    {
        $found = is_int($id) || (is_string($id) && ctype_digit($id)) ? SiteTextSuggestion::query()->find((int) $id) : null;

        if ($found === null) {
            throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
        }

        SiteTextSuggestion::query()
            ->where('locale', $found->locale)
            ->where('key', $found->key)
            ->where('kind', $found->kind)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * The suggestion, and every waiting or accepted one for its line, locked
     * in id order — itself read again under that lock.
     *
     * @return array{0: SiteTextSuggestion, 1: Collection<int, SiteTextSuggestion>}
     */
    private function lockedLine(mixed $id): array
    {
        $found = is_int($id) || (is_string($id) && ctype_digit($id)) ? SiteTextSuggestion::query()->find((int) $id) : null;

        if ($found === null) {
            throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
        }

        $line = SiteTextSuggestion::query()
            ->where('locale', $found->locale)
            ->where('key', $found->key)
            ->where('kind', $found->kind)
            ->whereIn('status', [SiteTextSuggestionStatus::Open, SiteTextSuggestionStatus::Accepted])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $suggestion = $line->firstWhere('id', $found->id) ?? SiteTextSuggestion::query()->lockForUpdate()->findOrFail($found->id);

        return [$suggestion, $line];
    }

    /** A language every line is read through when only its English matters: the English is the same in all. */
    private function anyTarget(): string
    {
        return (string) array_key_first(TranslationCenterPage::targets());
    }
}
