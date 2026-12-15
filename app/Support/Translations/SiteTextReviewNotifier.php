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

    public function tell(SiteTextSuggestion $suggestion, string $event, ?int $actorId = null): void
    {
        DB::afterCommit(function () use ($suggestion, $event, $actorId): void {
            try {
                $author = $suggestion->author_id === null || $suggestion->author_id === $actorId ? null : User::query()->find($suggestion->author_id);

                if ($author === null || ! Gate::forUser($author)->allows('translate-content')) {
                    return;
                }

                // Told only while it still stands, the suggestion locked as deciding locks it: an Undo accept
                // made between the decision and this notice either waits for it and takes it back, or came
                // first and the notice is not written.
                DB::transaction(function () use ($suggestion, $event, $author): void {
                    $now = SiteTextSuggestion::query()->lockForUpdate()->find($suggestion->id);

                    if ($now !== null && $now->status === self::STANDS[$event]) {
                        $author->notify(new SiteTextReviewNotice($now, $event));
                    }
                });
            } catch (Throwable $exception) {
                report($exception);
            }
        });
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
