<?php

namespace App\Support\Translations;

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
    public function tell(SiteTextSuggestion $suggestion, string $event, ?int $actorId = null): void
    {
        DB::afterCommit(function () use ($suggestion, $event, $actorId): void {
            try {
                $author = $suggestion->author_id === null || $suggestion->author_id === $actorId ? null : User::query()->find($suggestion->author_id);

                if ($author !== null && Gate::forUser($author)->allows('translate-content')) {
                    $author->notify(new SiteTextReviewNotice($suggestion, $event));
                }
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
