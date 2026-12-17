<?php

namespace App\Console\Commands;

use App\Actions\Translations\SettleSiteTextSuggestionsAction;
use Illuminate\Console\Command;

/**
 * Marks the accepted changes to the site's own text a release brought as on
 * the site (SettleSiteTextSuggestionsAction). Scheduled hourly, so the
 * Suggestions page says so by itself soon after a deploy.
 */
final class SettleSiteTextReviewsCommand extends Command
{
    protected $signature = 'translations:settle-reviews';

    protected $description = 'Mark the accepted changes to the site texts that the running release reads as on the site.';

    public function handle(SettleSiteTextSuggestionsAction $settle): int
    {
        $this->info("{$settle->handle()} accepted changes to the site texts are on the site now.");

        return self::SUCCESS;
    }
}
