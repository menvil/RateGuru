<?php

namespace App\Queries\Engagement;

use App\Models\AccountBrowser;
use App\Models\EngagementChallengeEntry;
use App\Models\TrafficVisit;
use App\Models\User;
use App\Support\Traffic\Capture\BotSignals;
use Carbon\CarbonImmutable;

/**
 * What an administrator weighs before giving a challenge prize
 * (docs/admin/engagement.md, "Challenges"): the browsers the member signed in
 * with that other accounts used too, visits from a hosting, cloud or VPN
 * network while they did it, visits from a country other than the one they
 * signed up in, and how fast they did it. None proves anything; together they
 * say how closely to look — low, medium or high.
 */
final class ChallengeRiskQuery
{
    /** Done in less than this from joining is fast enough to look at. */
    public const int FAST_MINUTES = 30;

    /** The most visits of a member's challenge days read for their networks and countries. */
    private const int VISITS = 500;

    /** @return array{level: string, factors: list<string>} */
    public function of(EngagementChallengeEntry $entry, CarbonImmutable $now): array
    {
        $member = User::query()->find($entry->user_id);
        $browsers = AccountBrowser::query()->where('user_id', $entry->user_id)->pluck('visitor_hash')->unique()->values()->all();
        $factors = [];

        $shared = $browsers === [] ? 0 : AccountBrowser::query()->whereIn('visitor_hash', $browsers)->where('user_id', '!=', $entry->user_id)->distinct()->count('user_id');

        if ($shared > 0) {
            $factors[] = 'The same browser as '.$shared.' other '.($shared === 1 ? 'account' : 'accounts');
        }

        $visits = $browsers === [] || $entry->joined_at === null ? collect() : TrafficVisit::query()->whereIn('visitor_hash', $browsers)
            ->whereBetween('arrived_at', [$entry->joined_at->utc(), ($entry->completed_at ?? $now)->utc()])
            ->orderByDesc('id')->limit(self::VISITS)->get(['country', 'quality_flags']);

        if ($visits->contains(fn (TrafficVisit $visit): bool => ($visit->quality_flags & BotSignals::DATACENTER) !== 0)) {
            $factors[] = 'Visits from a hosting, cloud or VPN network';
        }

        $signedUp = strtoupper((string) $member?->signup_country);
        $elsewhere = $visits->pluck('country')->filter()->map(fn (mixed $code): string => strtoupper((string) $code))->unique()->reject(fn (string $code): bool => $code === $signedUp)->values();

        if ($signedUp !== '' && $elsewhere->isNotEmpty()) {
            $factors[] = "Signed up in {$signedUp}, visits from ".$elsewhere->implode(', ');
        }

        if ($entry->joined_at !== null && $entry->completed_at !== null && $entry->joined_at->diffInMinutes($entry->completed_at) < self::FAST_MINUTES) {
            $factors[] = 'Done '.max(1, (int) $entry->joined_at->diffInMinutes($entry->completed_at)).' minutes after joining';
        }

        return ['level' => match (true) {
            count($factors) >= 2 => 'high',
            count($factors) === 1 => 'medium',
            default => 'low',
        }, 'factors' => $factors];
    }
}
