<?php

namespace App\Console\Commands;

use App\Actions\Engagement\RunStreaksAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The streaks' own times (RunStreaksAction): `--freezes` gives the week's
 * freezes, scheduled every day and giving them once a week; without it, the
 * evening reminders due now, scheduled every quarter of an hour.
 */
final class EngagementStreaksCommand extends Command
{
    protected $signature = 'engagement:streaks {--freezes : Give the week\'s freezes instead of the evening reminders}';

    protected $description = 'Give the week\'s streak freezes, or send the evening streak reminders due now';

    public function handle(RunStreaksAction $streaks): int
    {
        if ($this->option('freezes')) {
            $this->info('Gave freezes to '.$streaks->giveWeeklyFreezes().' members.');

            return self::SUCCESS;
        }

        $this->info('Reminded '.$streaks->remind(CarbonImmutable::now()).' members.');

        return self::SUCCESS;
    }
}
