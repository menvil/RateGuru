<?php

namespace App\Support\Translations;

use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Tells a suggestion's author what became of it (SiteTextReviewNotice) — once
 * the decision is committed, never for one rolled back — as long as they
 * still translate, and never about a decision of their own. A notice that
 * cannot be written is reported, never turning a decision already made into
 * an error.
 */
final class SiteTextReviewNotifier
{
    /** What a suggestion is while each notice about it is still true. */
    private const array STANDS = [
        SiteTextReviewNotice::ACCEPTED => SiteTextSuggestionStatus::Accepted,
        SiteTextReviewNotice::REJECTED => SiteTextSuggestionStatus::Rejected,
        SiteTextReviewNotice::ANSWERED => SiteTextSuggestionStatus::Answered,
        SiteTextReviewNotice::LIVE => SiteTextSuggestionStatus::Live,
        SiteTextReviewNotice::REPLACED => SiteTextSuggestionStatus::Superseded,
        SiteTextReviewNotice::REVERTED => SiteTextSuggestionStatus::Live,
    ];

    /**
     * $by: the other change the notice is about, which has to stand too — for
     * REVERTED the change back, for REPLACED the change accepted over this one.
     */
    public function tell(SiteTextSuggestion $suggestion, string $event, ?int $actorId = null, ?SiteTextSuggestion $by = null): void
    {
        // The decisions told of, as they are now: one undone and made again meanwhile is another decision, with its own notice.
        $decided = self::decision($suggestion);
        $byDecided = $by === null ? null : self::decision($by);

        DB::afterCommit(function () use ($suggestion, $event, $actorId, $by, $decided, $byDecided): void {
            try {
                $author = $suggestion->author_id === null || $suggestion->author_id === $actorId ? null : User::query()->find($suggestion->author_id);

                if ($author === null || ! Gate::forUser($author)->allows('translate-content')) {
                    return;
                }

                // Told only while it still stands, the suggestion locked as deciding locks it: an Undo accept
                // made between the decision and this notice either waits for it and takes it back, or came
                // first and the notice is not written.
                DB::transaction(function () use ($suggestion, $event, $author, $by, $decided, $byDecided): void {
                    // The recipient first, locked as closing an account locks it, and asked again: one closed
                    // since it was read is never written to.
                    $author = User::query()->lockForUpdate()->find($author->id);

                    if ($author === null || $author->isTombstoned() || ! Gate::forUser($author)->allows('translate-content')) {
                        return;
                    }

                    // Both changes locked in id order, as deciding and Undo accept take a line's, so none waits on another.
                    $locked = SiteTextSuggestion::query()
                        ->whereKey(array_values(array_filter([$suggestion->id, $by?->id])))
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');
                    $now = $locked->get($suggestion->id);
                    $other = $by === null ? null : $locked->get($by->id);
                    // The other change stands as the very decision told of: a change back while it is accepted or on
                    // the site; a replacement while it is still the one that closed this one — replaced itself since
                    // or not, it did replace it.
                    $otherStands = $by === null || ($other !== null && self::decision($other) === $byDecided && ($event === SiteTextReviewNotice::REPLACED
                        ? $now?->superseded_by === $other->id
                        : in_array($other->status, [SiteTextSuggestionStatus::Accepted, SiteTextSuggestionStatus::Live], true)));

                    if ($now === null || $now->status !== self::STANDS[$event] || self::decision($now) !== $decided || ! $otherStands) {
                        return;
                    }

                    // Once a decision: an acceptance undone and made again the same, within the same second, is
                    // told of once though both callbacks find it standing.
                    $stamp = sha1((string) $decided."\0".(string) $byDecided);
                    $told = $author->notifications()
                        ->where('type', SiteTextReviewNotice::class)
                        ->where('data->suggestion_id', $now->id)
                        ->where('data->event', $event)
                        ->where('data->decision', $stamp)
                        ->exists();

                    if (! $told) {
                        $author->notify(new SiteTextReviewNotice($now, $event, $event === SiteTextReviewNotice::REVERTED ? $other?->id : null, $stamp));
                    }
                });
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /** A decision as the database keeps it: when it was made, by whom, and what it accepted. */
    private static function decision(?SiteTextSuggestion $suggestion): ?string
    {
        return $suggestion === null ? null : implode("\0", [$suggestion->decided_at?->format('Y-m-d H:i:s') ?? '', (string) $suggestion->decided_by, (string) $suggestion->accepted]);
    }

    /** Takes back the revert told of through this change back: its acceptance undone, the line stays as it is. */
    public function retractRevertBy(SiteTextSuggestion $reverse): void
    {
        DatabaseNotification::query()
            ->where('type', SiteTextReviewNotice::class)
            ->where('data->event', SiteTextReviewNotice::REVERTED)
            ->where('data->reverse_id', $reverse->id)
            ->delete();
    }

    /**
     * Takes back what was told of the suggestions given, of the events given,
     * in one write.
     *
     * @param  list<int>  $suggestionIds
     * @param  list<string>  $events
     */
    public function retractAll(array $suggestionIds, array $events): void
    {
        if ($suggestionIds === [] || $events === []) {
            return;
        }

        DatabaseNotification::query()
            ->where('type', SiteTextReviewNotice::class)
            ->whereIn('data->suggestion_id', $suggestionIds)
            ->whereIn('data->event', $events)
            ->delete();
    }

    /** Takes back what was told of a suggestion: an acceptance undone is no longer a promise. */
    public function retract(SiteTextSuggestion $suggestion, string $event): void
    {
        DatabaseNotification::query()
            ->where('type', SiteTextReviewNotice::class)
            ->where('data->suggestion_id', $suggestion->id)
            ->where('data->event', $event)
            ->delete();
    }
}
