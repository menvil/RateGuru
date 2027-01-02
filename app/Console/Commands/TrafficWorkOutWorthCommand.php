<?php

namespace App\Console\Commands;

use App\Actions\Traffic\RevalueOpenVisitsAction;
use App\Actions\Traffic\WorkOutChancesAction;
use App\Actions\Traffic\WorkOutGoalChancesAction;
use App\Models\TrafficChanceRun;
use App\Models\TrafficPriceSet;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reads the matured visits, works out from them the chances of every goal
 * with a price, and brings the open visits' worth up to date
 * (docs/architecture/traffic.md, "Worth"). Nightly; and every five minutes
 * with --when-changed, which does the work only when the country groups were
 * changed since the last run — and, when the goals with a price or what they
 * count were, works out their chances alone.
 */
final class TrafficWorkOutWorthCommand extends Command
{
    protected $signature = 'traffic:work-out-worth {--when-changed : Only when the country groups or the goals with a price changed since the last run}';

    protected $description = 'Work out what each step of the traffic is worth, and revalue the open visits.';

    public function handle(WorkOutChancesAction $chances, RevalueOpenVisitsAction $revalue, WorkOutGoalChancesAction $goals): int
    {
        $now = CarbonImmutable::now();
        $last = TrafficChanceRun::query()->where('status', 'finished')->orderByDesc('id')->first();
        $whenChanged = (bool) $this->option('when-changed');

        $anew = ! $whenChanged || $this->groupsChanged($last);

        if ($anew) {
            $last = $chances->handle($whenChanged ? 'groups' : 'nightly', $now);
            $this->info("Worked out from {$last->visits_scanned} visits.");
        } elseif ($last === null || ! $goals->isBehind($last)) {
            return self::SUCCESS;
        }

        $counted = $goals->handle($last);
        $this->info($counted === null ? 'The chances of the goals wait for the moments to be up to date.' : "The chances of {$counted} goals worked out.");

        // Every night, whether or not a goal was counted: the visits age, and those past their time close.
        if ($anew || (int) $counted > 0) {
            $this->info("{$revalue->handle($now)} open visits revalued.");
        }

        return self::SUCCESS;
    }

    private function groupsChanged(?TrafficChanceRun $last): bool
    {
        if ($last === null) {
            return false;
        }

        $current = TrafficPriceSet::current();

        return $current->id !== $last->price_set_id
            && $current->country_groups !== TrafficPriceSet::query()->find($last->price_set_id)?->country_groups;
    }
}
