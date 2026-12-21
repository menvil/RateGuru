<?php

namespace App\Console\Commands;

use App\Actions\Engagement\RecordKeptCommentsAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Records for Engagement the comments members wrote that stayed up through moderation for 48 hours
 * (docs/architecture/engagement.md, "What the site records").
 */
final class EngagementRecordKeptCommentsCommand extends Command
{
    protected $signature = 'engagement:record-kept-comments';

    protected $description = 'Record for Engagement the comments members wrote that stayed up through moderation for 48 hours.';

    public function handle(RecordKeptCommentsAction $record): int
    {
        $found = $record->handle(CarbonImmutable::now());

        $this->info("Found {$found} ".($found === 1 ? 'comment kept' : 'comments kept').'.');

        return self::SUCCESS;
    }
}
