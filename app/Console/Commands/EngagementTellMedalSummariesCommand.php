<?php

namespace App\Console\Commands;

use App\Actions\Engagement\TellMedalSummariesAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Tells members, in one notice each, of the medals they were given without a
 * word (TellMedalSummariesAction). Scheduled every ten minutes.
 */
final class EngagementTellMedalSummariesCommand extends Command
{
    protected $signature = 'engagement:tell-medal-summaries';

    protected $description = 'Tell each member, in one notice, of the medals they were given without a word each';

    public function handle(TellMedalSummariesAction $tell): int
    {
        $this->info('Told '.$tell->handle(CarbonImmutable::now()).' members.');

        return self::SUCCESS;
    }
}
