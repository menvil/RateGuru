<?php

namespace App\Console\Commands;

use App\Actions\Notifications\TellActivitySummariesAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Tells members, in the evening of their own time, how many votes and
 * followers the day brought (TellActivitySummariesAction). Scheduled every ten
 * minutes: the evening comes at another hour in every time zone.
 */
final class NotificationsTellSummariesCommand extends Command
{
    protected $signature = 'notifications:tell-summaries';

    protected $description = 'Tell each member, once in the evening of their own time, of the votes and followers the day brought';

    public function handle(TellActivitySummariesAction $tell): int
    {
        $this->info('Told '.$tell->handle(CarbonImmutable::now()).' members.');

        return self::SUCCESS;
    }
}
