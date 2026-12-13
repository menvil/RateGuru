<?php

namespace App\Console\Commands;

use App\Actions\Engagement\CloseBoardsAction;
use App\Actions\Engagement\FillBoardsWithPersonasAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Keeps the Personas' scores on the leaderboards they fill (FillBoardsWithPersonasAction), then closes the periods that
 * are over (CloseBoardsAction): scheduled every hour.
 */
final class EngagementBoardsCommand extends Command
{
    protected $signature = 'engagement:boards';

    protected $description = 'Keep the Personas’ scores on the leaderboards they fill, then close the periods that are over: places fixed, facts told, medals given';

    public function handle(FillBoardsWithPersonasAction $personas, CloseBoardsAction $boards): int
    {
        $now = CarbonImmutable::now();

        $this->info('Persona scores kept: '.$personas->handle($now));
        $this->info('Periods closed: '.$boards->handle($now));

        return self::SUCCESS;
    }
}
