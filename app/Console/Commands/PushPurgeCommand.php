<?php

namespace App\Console\Commands;

use App\Actions\Push\PurgePushRecordsAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Deletes web push's records past their keeping (docs/architecture/push.md, "Retention"). */
final class PushPurgeCommand extends Command
{
    protected $signature = 'push:purge';

    protected $description = 'Delete web push records past their keeping.';

    public function handle(PurgePushRecordsAction $purge): int
    {
        $this->info('Deleted '.$purge->handle(CarbonImmutable::now()).' push records.');

        return self::SUCCESS;
    }
}
