<?php

namespace App\Console\Commands;

use App\Models\SiteTextBatch;
use App\Models\SiteTextSuggestion;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Deletes the suggested changes to the site's own text that closed more than
 * RETENTION_MONTHS ago — on the site, rejected, withdrawn, outdated or
 * superseded — and then the batches left with nothing in them. A suggestion
 * still waiting or accepted is never deleted, however old; nor is a check a
 * translator made (site_text_reviews), which says where a line stands now.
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

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subMonths(self::RETENTION_MONTHS);
        $deleted = 0;

        do {
            $ids = SiteTextSuggestion::query()
                ->whereNotNull('closed_at')
                ->where('closed_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                $deleted += SiteTextSuggestion::query()->whereKey($ids)->delete();
            }
        } while (count($ids) === self::CHUNK);

        $batches = SiteTextBatch::query()->whereDoesntHave('suggestions')->delete();

        $this->info("Deleted {$deleted} suggested changes to the site texts closed more than ".self::RETENTION_MONTHS." months ago, and {$batches} empty batches.");

        return self::SUCCESS;
    }
}
