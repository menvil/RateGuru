<?php

namespace App\Console\Commands;

use App\Actions\Engagement\RecordHotPostsAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Records for Engagement the posts on the first page of Hot
 * (docs/architecture/engagement.md, "What the site records").
 */
final class EngagementRecordHotPostsCommand extends Command
{
    protected $signature = 'engagement:record-hot-posts';

    protected $description = 'Record for Engagement the posts on the first page of Hot.';

    public function handle(RecordHotPostsAction $record): int
    {
        $found = $record->handle(CarbonImmutable::now());

        $this->info("Found {$found} ".($found === 1 ? 'post on the first page of Hot' : 'posts on the first page of Hot').'.');

        return self::SUCCESS;
    }
}
