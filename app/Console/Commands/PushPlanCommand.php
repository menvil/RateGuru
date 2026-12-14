<?php

namespace App\Console\Commands;

use App\Actions\Push\PlanDailyPushesAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Queues the daily push of everyone whose evening slot is open
 * (docs/architecture/push.md, "The daily push"). Every ten minutes; while
 * web push is off it does nothing.
 */
final class PushPlanCommand extends Command
{
    protected $signature = 'push:plan';

    protected $description = 'Queue the daily push of everyone whose evening slot is open.';

    public function handle(PlanDailyPushesAction $plan): int
    {
        $this->info('Queued '.$plan->handle(CarbonImmutable::now()).' pushes.');

        return self::SUCCESS;
    }
}
