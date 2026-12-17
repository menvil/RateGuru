<?php

namespace App\Console\Commands;

use App\Enums\SiteTextSuggestionStatus;
use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use App\Notifications\SiteTextReviewNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the suggested changes to the site's own text that closed more than
 * RETENTION_MONTHS ago — on the site, answered, rejected, withdrawn,
 * outdated or superseded — and then the batches left with nothing in them. A suggestion
 * still waiting or accepted is never deleted, however old, nor one closed by
 * a change still accepted, which Undo accept opens again; nor is a check a
 * translator made (site_text_reviews), which says where a line stands now.
 * The Translation notices about them go after the same 12 months.
 *
 * In small batches by primary key; the cutoff is fixed when the run starts,
 * so a run interrupted, or run twice, simply deletes what is still older.
 */
final class PurgeSiteTextReviewsCommand extends Command
{
    public const int RETENTION_MONTHS = 12;

    private const int CHUNK = 500;

    protected $signature = 'translations:purge-reviews';

    protected $description = 'Delete suggested changes to the site texts closed more than 12 months ago, and the batches left empty.';

    /**
     * The suggestions a change still waiting or accepted closed, and those
     * each of them closed in turn, down the chain: Undo accept on the change
     * opens the first again, an Undo accept on that one the next.
     *
     * @return list<int>
     */
    private function neededForUndo(): array
    {
        // The waiting and accepted ones locked while the chains are followed: an Undo accept or an acceptance
        // waits for the walk, so no link of a chain moves between two of its reads. Rows a later Undo accept
        // reopens are in the set already; the deleting after it needs no lock.
        return DB::transaction(function (): array {
            $needed = [];
            $closers = SiteTextSuggestion::query()->whereIn('status', [SiteTextSuggestionStatus::Open, SiteTextSuggestionStatus::Accepted])->orderBy('id')->lockForUpdate()->pluck('id')->all();

            while ($closers !== []) {
                $closed = SiteTextSuggestion::query()
                    ->where('status', SiteTextSuggestionStatus::Superseded)
                    ->whereIn('superseded_by', $closers)
                    ->whereKeyNot($needed)
                    ->pluck('id')
                    ->all();

                array_push($needed, ...$closed);
                $closers = $closed;
            }

            return $needed;
        });
    }

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subMonths(self::RETENTION_MONTHS);
        $deleted = 0;
        $needed = $this->neededForUndo();

        do {
            $ids = SiteTextSuggestion::query()
                ->whereIn('status', array_filter(SiteTextSuggestionStatus::cases(), fn (SiteTextSuggestionStatus $status): bool => $status->isClosed()))
                ->whereNotNull('closed_at')
                ->where('closed_at', '<', $cutoff)
                // One Undo accept could still open again, through however many acceptances, is kept.
                ->whereKeyNot($needed)
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                $deleted += SiteTextSuggestion::query()->whereKey($ids)->delete();
            }
        } while (count($ids) === self::CHUNK);

        $batches = SiteTextBatch::query()->whereDoesntHave('suggestions')->delete();

        // What translators were told, kept no longer than what it was about.
        DatabaseNotification::query()->where('type', SiteTextReviewNotice::class)->where('created_at', '<', $cutoff)->delete();

        $this->info("Deleted {$deleted} suggested changes to the site texts closed more than ".self::RETENTION_MONTHS." months ago, and {$batches} empty batches.");

        return self::SUCCESS;
    }
}
