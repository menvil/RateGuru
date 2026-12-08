<?php

namespace App\Console\Commands;

use App\Actions\Votes\PurgeWaitingVotesAction;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Deletes the votes that waited too long for an account: a guest's after the
 * days Settings → Guest votes keeps them (docs/architecture/guest-votes.md).
 */
final class VotesPurgeWaitingCommand extends Command
{
    protected $signature = 'votes:purge-waiting';

    protected $description = 'Delete the votes that waited for an account longer than Settings → Guest votes keeps them.';

    public function handle(ProjectSettingsManager $settings, PurgeWaitingVotesAction $purge): int
    {
        $deleted = $purge->handle(CarbonImmutable::now(), $settings->current()->guestVotes()->keepDays);

        $this->info("Deleted {$deleted} waiting ".($deleted === 1 ? 'vote' : 'votes').'.');

        return self::SUCCESS;
    }
}
