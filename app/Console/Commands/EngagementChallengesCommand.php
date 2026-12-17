<?php

namespace App\Console\Commands;

use App\Actions\Engagement\SettleChallengesAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Keeps the challenges as time passes (SettleChallengesAction): members out of time, their seats free, and challenges
 * past their closing finished once nobody is left doing their tasks. Scheduled every fifteen minutes.
 */
final class EngagementChallengesCommand extends Command
{
    protected $signature = 'engagement:challenges';

    protected $description = 'Put the members still doing a challenge’s tasks once they are due out of time — completing those who did them in their days after all — and finish the challenges past their closing';

    public function handle(SettleChallengesAction $challenges): int
    {
        $settled = $challenges->handle(CarbonImmutable::now());

        $this->info("Done in their days after all: {$settled['completed']}");
        $this->info("Out of time: {$settled['expired']}");
        $this->info("Challenges finished: {$settled['finished']}");

        return self::SUCCESS;
    }
}
