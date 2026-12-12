<?php

namespace App\Console\Commands;

use App\Actions\Engagement\CloseBoardsAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Closes the leaderboards' periods that are over (CloseBoardsAction): scheduled every hour. */
final class EngagementBoardsCommand extends Command
{
    protected $signature = 'engagement:boards';

    protected $description = 'Close the leaderboards’ periods that are over: places fixed, facts told, medals given';

    public function handle(CloseBoardsAction $boards): int
    {
        $this->info('Periods closed: '.$boards->handle(CarbonImmutable::now()));

        return self::SUCCESS;
    }
}
