<?php

namespace App\Console\Commands;

use App\Actions\Engagement\PurgeGuestEngagementFactsAction;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Deletes the facts guests' browsers gathered that no account took within the
 * days Settings → Guest votes keeps a guest's waiting votes
 * (docs/architecture/engagement.md, "Guests").
 */
final class EngagementPurgeGuestFactsCommand extends Command
{
    protected $signature = 'engagement:purge-guest-facts';

    protected $description = 'Delete the facts of guests\' browsers no account took within the days Settings → Guest votes keeps them.';

    public function handle(ProjectSettingsManager $settings, PurgeGuestEngagementFactsAction $purge): int
    {
        $deleted = $purge->handle(CarbonImmutable::now(), $settings->current()->guestVotes()->keepDays);

        $this->info("Deleted {$deleted} guest ".($deleted === 1 ? 'fact' : 'facts').'.');

        return self::SUCCESS;
    }
}
