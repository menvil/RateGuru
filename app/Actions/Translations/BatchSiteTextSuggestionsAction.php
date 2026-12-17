<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionStatus;
use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Puts the accepted changes to the site's own text in a batch — every one not
 * in a batch yet, or those of one language — to hand to whoever makes the next
 * release as a downloaded file (SiteTextBatchFile); and takes one out of its
 * batch again, before it is taken back or another change to its line is
 * accepted. A batch left with nothing in it is gone; its number is not used
 * again. Nothing here changes the site.
 *
 * Both lock the suggestions they move, in id order, as deciding does, so a
 * suggestion is never put in a batch while it is being taken back.
 */
final class BatchSiteTextSuggestionsAction
{
    /** @throws CannotSuggestSiteTextChangeException */
    public function create(User $actor, mixed $language = ''): SiteTextBatch
    {
        $this->mayBatch($actor);
        $language = is_string($language) ? $language : '';

        return DB::transaction(function () use ($actor, $language): SiteTextBatch {
            $accepted = SiteTextSuggestion::query()
                ->where('status', SiteTextSuggestionStatus::Accepted)
                ->whereNull('batch_id')
                ->when($language !== '', fn ($query) => $query->where('locale', $language))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            if ($accepted->isEmpty()) {
                throw CannotSuggestSiteTextChangeException::becauseNothingWaitsForABatch();
            }

            $batch = SiteTextBatch::query()->create(['created_by' => $actor->id]);

            SiteTextSuggestion::query()->whereKey($accepted->all())->update(['batch_id' => $batch->id]);

            return $batch;
        });
    }

    /** @throws CannotSuggestSiteTextChangeException */
    public function takeOut(User $actor, mixed $id): SiteTextSuggestion
    {
        $this->mayBatch($actor);

        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;

        return DB::transaction(function () use ($id): SiteTextSuggestion {
            $suggestion = $id === null ? null : SiteTextSuggestion::query()->lockForUpdate()->find($id);

            if ($suggestion === null) {
                throw CannotSuggestSiteTextChangeException::becauseTheSuggestionIsUnknown();
            }

            if ($suggestion->status !== SiteTextSuggestionStatus::Accepted || $suggestion->batch_id === null) {
                throw CannotSuggestSiteTextChangeException::becauseItIsNotInABatch();
            }

            $batch = $suggestion->batch_id;
            $suggestion->update(['batch_id' => null]);

            // The batch locked before it is found empty, so two changes taken out of it at once
            // cannot each still see the other in it and leave it empty for good.
            SiteTextBatch::query()->whereKey($batch)->lockForUpdate()->first();

            if (! SiteTextSuggestion::query()->where('batch_id', $batch)->exists()) {
                SiteTextBatch::query()->whereKey($batch)->delete();
            }

            return $suggestion;
        });
    }

    /** Batches are an administrator's: the one who answers for what the site says. */
    private function mayBatch(User $actor): void
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }
    }
}
