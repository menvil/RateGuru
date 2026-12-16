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
        return $this->ofMany([$entry], $now)[(int) $entry->id];
    }

    /**
     * What to weigh for each of a page of entries: their members and the browsers they and others signed in with read
     * once for all of them, the visits of each one's own challenge days apart.
     *
     * @param  iterable<EngagementChallengeEntry>  $entries
     * @return array<int, array{level: string, factors: list<string>}> by entry id
     */
    public function ofMany(iterable $entries, CarbonImmutable $now): array
    {
        $entries = collect($entries);
        $userIds = $entries->map(fn (EngagementChallengeEntry $entry): int => (int) $entry->user_id)->unique()->values()->all();

        if ($userIds === []) {
            return [];
        }

        $countries = User::query()->whereKey($userIds)->pluck('signup_country', 'id');
        $browsers = AccountBrowser::query()->whereIn('user_id', $userIds)->get(['user_id', 'visitor_hash'])
            ->groupBy('user_id')->map(fn ($rows): array => $rows->pluck('visitor_hash')->unique()->values()->all());
        $hashes = $browsers->flatten()->unique()->values()->all();
        // The accounts that signed in with each of those browsers.
        $accountsOf = $hashes === [] ? collect() : AccountBrowser::query()->whereIn('visitor_hash', $hashes)->get(['user_id', 'visitor_hash'])
            ->groupBy('visitor_hash')->map(fn ($rows): array => $rows->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all());

        return $entries->mapWithKeys(function (EngagementChallengeEntry $entry) use ($now, $countries, $browsers, $accountsOf): array {
            $mine = $browsers->get($entry->user_id, []);
            $factors = [];
            $shared = collect($mine)->flatMap(fn (string $hash): array => $accountsOf->get($hash, []))->unique()
                ->reject(fn (int $id): bool => $id === (int) $entry->user_id)->count();

            if ($shared > 0) {
                $factors[] = 'The same browser as '.$shared.' other '.($shared === 1 ? 'account' : 'accounts');
            }

            $visits = $mine === [] || $entry->joined_at === null ? collect() : TrafficVisit::query()->whereIn('visitor_hash', $mine)
                ->whereBetween('arrived_at', [$entry->joined_at->utc(), ($entry->completed_at ?? $now)->utc()])
                ->orderByDesc('id')->limit(self::VISITS)->get(['country', 'bot_flags']);

            // The request's own network, as the visit was opened with it (BotSignals) — never the presence checks.
            if ($visits->contains(fn (TrafficVisit $visit): bool => ((int) $visit->bot_flags & BotSignals::DATACENTER) !== 0)) {
                $factors[] = 'Visits from a hosting, cloud or VPN network';
            }

            $signedUp = strtoupper((string) $countries->get($entry->user_id));
            $elsewhere = $visits->pluck('country')->filter()->map(fn (mixed $code): string => strtoupper((string) $code))->unique()->reject(fn (string $code): bool => $code === $signedUp)->values();

            if ($signedUp !== '' && $elsewhere->isNotEmpty()) {
                $factors[] = "Signed up in {$signedUp}, visits from ".$elsewhere->implode(', ');
            }

            if ($entry->joined_at !== null && $entry->completed_at !== null && $entry->joined_at->diffInMinutes($entry->completed_at) < self::FAST_MINUTES) {
                $factors[] = 'Done '.max(1, (int) $entry->joined_at->diffInMinutes($entry->completed_at)).' minutes after joining';
            }

            return [(int) $entry->id => ['level' => match (true) {
                count($factors) >= 2 => 'high',
                count($factors) === 1 => 'medium',
                default => 'low',
            }, 'factors' => $factors]];
        })->all();
    }
}
