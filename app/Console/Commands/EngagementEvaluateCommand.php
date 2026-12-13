<?php

namespace App\Console\Commands;

use App\Actions\Engagement\EvaluateEngagementAction;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\EngagementXpRule;
use Illuminate\Console\Command;
use Throwable;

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
        $failed = 0;
        $query = EngagementFact::query()
            ->whereNotNull('user_id')
            // Only facts worth XP: the rest — a round answered, a level reached — are never looked at, so a member with
            // only those left is not run again and again.
            ->whereIn('signal', EngagementXpRule::signals())
            // Members only: an account no longer one keeps facts no run gives XP for.
            ->whereHas('user', fn ($query) => $query->where('role', UserRole::User->value)->whereNull('anonymized_at'))
            ->whereNotExists(fn ($query) => $query->from('engagement_xp_entries')->whereColumn('engagement_xp_entries.fact_id', 'engagement_facts.id'))
            ->when($this->option('user') !== null, fn ($query) => $query->where('user_id', (int) $this->option('user')))
            ->distinct()
            ->orderBy('user_id');

        foreach ($query->pluck('user_id') as $userId) {
            // A member whose run fails is reported and left for the next run — their facts stay without entries — and
            // the others are looked at.
            try {
                while ($evaluate->handle((int) $userId)) {
                    // Another batch of the member's facts.
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed++;

                continue;
            }

            $members++;
        }

        $this->info("Looked at {$members} ".($members === 1 ? 'member' : 'members').'.');

        if ($failed > 0) {
            $this->error("Could not look at {$failed} ".($failed === 1 ? 'member' : 'members').'; their facts wait for the next run.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
