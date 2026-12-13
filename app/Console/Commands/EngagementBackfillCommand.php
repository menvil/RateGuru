<?php

namespace App\Console\Commands;

use App\Actions\Engagement\BackfillEngagementFactsAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Brings the site's history into the journal Engagement reads
 * (docs/architecture/engagement.md, "The history"). Safe to run again: it
 * adds only what is new. Run once before XP, medals or streaks are switched
 * on, so they count what members did before them.
 */
final class EngagementBackfillCommand extends Command
{
    protected $signature = 'engagement:backfill {--source=* : Read only these parts of the history}';

    protected $description = 'Bring the site\'s history into the Engagement journal: every fact once, dated when it happened.';

    public function handle(BackfillEngagementFactsAction $backfill): int
    {
        // Only an empty name is dropped: "0" is a name, and an unknown one.
        $only = array_values(array_filter(array_map('strval', (array) $this->option('source')), fn (string $source): bool => $source !== ''));
        $unknown = array_diff($only, BackfillEngagementFactsAction::SOURCES);

        if ($unknown !== []) {
            $this->error('Unknown part of the history: '.implode(', ', $unknown).'. The parts are: '.implode(', ', BackfillEngagementFactsAction::SOURCES).'.');

            return self::INVALID;
        }

        $written = $backfill->handle(CarbonImmutable::now(), $only, fn (string $source, int $count) => $this->line("{$source}: {$count} new ".($count === 1 ? 'fact' : 'facts')));

        $this->info('Done: '.array_sum($written).' new facts.');

        return self::SUCCESS;
    }
}
