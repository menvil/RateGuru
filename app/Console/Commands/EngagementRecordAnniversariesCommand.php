<?php

namespace App\Console\Commands;

use App\Actions\Engagement\RecordAnniversariesAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Records for Engagement the sign-up anniversaries of members whose own day it is
 * (docs/architecture/engagement.md, "What the site records").
 */
final class EngagementRecordAnniversariesCommand extends Command
{
    protected $signature = 'engagement:record-anniversaries';

    protected $description = 'Record for Engagement the sign-up anniversaries of members whose own day it is.';

    public function handle(RecordAnniversariesAction $record): int
    {
        $found = $record->handle(CarbonImmutable::now());

        $this->info("Found {$found} ".($found === 1 ? 'anniversary' : 'anniversaries').'.');

        return self::SUCCESS;
    }
}
