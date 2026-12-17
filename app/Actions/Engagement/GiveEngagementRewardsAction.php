<?php

namespace App\Actions\Engagement;

use App\Models\User;
use App\Support\Engagement\QuestRewards;
use App\Support\Engagement\StreakTracker;
use Carbon\CarbonImmutable;

/**
 * A quest's or a challenge's reward given (QuestRewards), but for its XP, which
 * the fact of completing it carries: its medal — named by its key — and its
 * streak freezes, up to the most a member holds. Called inside the
 * completion's transaction.
 */
final class GiveEngagementRewardsAction
{
    public function __construct(private readonly AwardMedalsAction $medals, private readonly StreakTracker $streaks) {}

    /** @param  list<array<string, mixed>>  $rewards */
    public function handle(User $member, array $rewards, CarbonImmutable $now, string $localDay, string $source): void
    {
        foreach ($rewards as $reward) {
            match ($reward['type'] ?? null) {
                QuestRewards::MEDAL => $this->medals->reward($member, (string) ($reward['medal'] ?? ''), $now, $localDay, $source),
                QuestRewards::FREEZES => $this->streaks->giveFreezes((int) $member->id, (int) ($reward['count'] ?? 0), $localDay),
                default => null,
            };
        }
    }
}
