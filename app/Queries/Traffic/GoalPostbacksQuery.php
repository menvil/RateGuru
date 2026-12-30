<?php

namespace App\Queries\Traffic;

use App\Contracts\Persistence\RawSqlPersistenceBoundary;
use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Models\TrafficConversion;
use App\Models\TrafficPostbackRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The postbacks of a goal of Analytics → Funnels (docs/architecture/
 * traffic.md, "Postbacks of a goal"): the rules of it, what became of the
 * clicks that brought it, and the latest of them.
 *
 * @phpstan-type Outcome array{source: int, campaign: int|null, skip: TrafficPostbackSkip|null, status: TrafficPostbackStatus|null, clicks: int}
 */
final class GoalPostbacksQuery implements RawSqlPersistenceBoundary
{
    /** @return Collection<int, TrafficPostbackRule> those on and off, by source */
    public function rules(int $goalId): Collection
    {
        return TrafficPostbackRule::query()->where('event', TrafficEvent::FunnelGoal)->where('goal_id', $goalId)
            ->with(['source', 'campaign'])->orderBy('source_id')->orderBy('position')->orderBy('id')->get();
    }

    /**
     * The postbacks that are on, of every network: which goals each is told
     * of, for which campaign, and whether of the milestones games set.
     *
     * @return Collection<int, TrafficPostbackRule>
     */
    public function on(): Collection
    {
        return TrafficPostbackRule::query()->where('enabled', true)
            ->whereIn('event', [TrafficEvent::FunnelGoal, TrafficEvent::Goal, TrafficEvent::Account])->get(['id', 'source_id', 'event', 'goal_id', 'campaign_id']);
    }

    /**
     * The clicks that brought it between two moments, by where they came
     * from and what became of their postback: why none was sent, or how far
     * the one there is got; neither, where none was queued.
     *
     * @return list<Outcome>
     */
    public function outcomes(int $goalId, CarbonImmutable $from, CarbonImmutable $before): array
    {
        return TrafficConversion::query()
            ->join('traffic_visits AS v', 'v.id', '=', 'traffic_conversions.visit_id')
            ->leftJoin('traffic_postbacks AS p', 'p.conversion_id', '=', 'traffic_conversions.id')
            ->where('traffic_conversions.goal_id', $goalId)
            ->where('traffic_conversions.occurred_at', '>=', $from)->where('traffic_conversions.occurred_at', '<', $before)
            ->groupBy('traffic_conversions.source_id', 'v.campaign_id', 'traffic_conversions.postback_skip', 'p.status')
            ->select(['traffic_conversions.source_id', 'v.campaign_id', 'traffic_conversions.postback_skip', 'p.status'])
            ->selectRaw('COUNT(*) AS clicks', [])
            ->toBase()->get()->map(fn (object $row): array => [
                'source' => (int) $row->source_id,
                'campaign' => $row->campaign_id === null ? null : (int) $row->campaign_id,
                'skip' => $row->postback_skip === null ? null : TrafficPostbackSkip::from($row->postback_skip),
                'status' => $row->status === null ? null : TrafficPostbackStatus::from($row->status),
                'clicks' => (int) $row->clicks,
            ])->values()->all();
    }

    /** @return Collection<int, TrafficConversion> the latest clicks that brought it, whenever */
    public function latest(int $goalId, int $limit): Collection
    {
        return TrafficConversion::query()->where('goal_id', $goalId)
            ->with(['source:id,name', 'visit:id,arrived_at,visitor_hash,campaign_id', 'visit.campaign', 'postbacks'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit($limit)->get();
    }
}
