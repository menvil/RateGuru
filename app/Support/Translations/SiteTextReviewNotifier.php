<?php

namespace App\Support\Translations;

use App\Models\SiteTextSuggestion;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Tells a suggestion's author what became of it (SiteTextReviewNotice) — once
 * the decision is committed, never for one rolled back — as long as they
 * still translate, and never about their own decision.
 */
final class SiteTextReviewNotifier
{
    public function tell(SiteTextSuggestion $suggestion, string $event, ?User $actor = null): void
    {
        DB::afterCommit(function () use ($suggestion, $event, $actor): void {
            $author = $suggestion->author_id === null ? null : User::query()->find($suggestion->author_id);

            if ($author === null || $author->id === $actor?->id || ! Gate::forUser($author)->allows('translate-content')) {
                return;
            }

            $author->notify(new SiteTextReviewNotice($suggestion, $event));
        });
    }
}
