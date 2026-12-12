<?php

namespace App\Console\Commands;

use App\Actions\Engagement\EvaluateEngagementAction;
use App\Models\EngagementFact;
use Illuminate\Console\Command;

/**
 * Gives every member XP for the facts not looked at yet, and sets their level
 * (docs/architecture/engagement.md, "XP and levels"): after the history is
 * brought in (`engagement:backfill`), whose facts no job was queued for. Safe
 * to run again: a fact is looked at once.
 */
final class EngagementEvaluateCommand extends Command
{
    protected $signature = 'engagement:evaluate {--user= : One member\'s id}';

    protected $description = 'Give members XP for the Engagement facts not looked at yet, and set their levels.';

    public function handle(EvaluateEngagementAction $evaluate): int
    {
        $members = 0;
        $query = EngagementFact::query()
            ->whereNotNull('user_id')
            ->whereNotExists(fn ($query) => $query->from('engagement_xp_entries')->whereColumn('engagement_xp_entries.fact_id', 'engagement_facts.id'))
            ->when($this->option('user') !== null, fn ($query) => $query->where('user_id', (int) $this->option('user')))
            ->distinct()
            ->orderBy('user_id');

        foreach ($query->pluck('user_id') as $userId) {
            while ($evaluate->handle((int) $userId)) {
                // Another batch of the member's facts.
            }

            $members++;
        }

        $this->info("Looked at {$members} ".($members === 1 ? 'member' : 'members').'.');

        return self::SUCCESS;
    }
}
