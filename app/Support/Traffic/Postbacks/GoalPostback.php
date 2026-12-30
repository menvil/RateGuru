<?php

namespace App\Support\Traffic\Postbacks;

use App\Enums\BuiltInGoal;
use App\Enums\FunnelOrder;
use App\Enums\FunnelStepType;
use App\Enums\TrafficEvent;
use App\Exceptions\Analytics\InvalidFunnelException;
use App\Models\Funnel;
use App\Models\TrafficPostbackRule;
use App\Queries\Users\UnconfirmedAccountsQuery;
use App\Support\Analytics\Funnels\FunnelDefinition;
use Illuminate\Support\Collection;

/**
 * When a network can be told of a goal of Analytics → Funnels: once it is
 * reached, or at a step on the way — one between its first and its last, and
 * only where the steps are in order, or there is no way to be so far along.
 */
final class GoalPostback
{
    /** @return list<int> the steps on the way it can be told at, as how many of them are enough */
    public static function stops(Funnel $goal): array
    {
        try {
            $counts = $goal->counts();
        } catch (InvalidFunnelException) {
            return [];
        }

        return $counts->order === FunnelOrder::InOrder && count($counts->steps) > 2 ? range(2, count($counts->steps) - 1) : [];
    }

    /** Whether the site's own milestone tells of the goal as well, so its network isn't told by both: of an account, whoever confirmed one. */
    public static function isToldBy(TrafficEvent $event, Funnel $goal): bool
    {
        return $event === TrafficEvent::Account && $goal->built_in === BuiltInGoal::Account;
    }

    /**
     * What a campaign's network is told of by these rules, all of its source
     * and on, for a goal: of the goal itself — by a rule of it for every
     * campaign or this one, or by the site's own milestone —, only of
     * whatever goal each game has, or of nothing.
     *
     * @param  Collection<int, TrafficPostbackRule>  $on
     * @return 'goal'|'game'|'nothing'
     */
    public static function toldOf(Funnel $goal, int $campaignId, Collection $on): string
    {
        return match (true) {
            $on->contains(fn (TrafficPostbackRule $rule): bool => self::covers($goal, $campaignId, $rule->event, $rule->goal_id, $rule->campaign_id)) => 'goal',
            $on->contains(fn (TrafficPostbackRule $rule): bool => $rule->event === TrafficEvent::Goal) => 'game',
            default => 'nothing',
        };
    }

    /**
     * Whether the rules of a source, as its editor has them, tell of the goal
     * already, on or off: the one there is is switched on, never doubled. Of
     * a goal archived any rule of it counts: there is only what is left to be
     * removed.
     *
     * @param  int|null  $campaignId  none for every campaign
     * @param  array<array-key, array<string, mixed>>  $drafts
     */
    public static function isAmong(array $drafts, Funnel $goal, ?int $campaignId): bool
    {
        return array_any($drafts, function (array $draft) use ($goal, $campaignId): bool {
            $event = TrafficEvent::tryFrom((string) $draft['event']);
            [$of, $for] = [(int) $draft['goal_id'], (int) $draft['campaign_id']];

            return $event !== null && self::covers($goal, $campaignId, $event, $of, $goal->isArchived() || $for === 0 ? null : $for);
        });
    }

    /** Whether a rule tells of the goal for a campaign's clicks, or for all of them: one of it for every campaign, or this one, or the site's own milestone. */
    private static function covers(Funnel $goal, ?int $campaignId, TrafficEvent $event, ?int $ofGoal, ?int $forCampaign): bool
    {
        return $event === TrafficEvent::FunnelGoal
            ? $ofGoal === $goal->id && ($forCampaign === null || $forCampaign === $campaignId)
            : self::isToldBy($event, $goal);
    }

    /** Whether what ends it is an account confirmed, which counts for a click some days after its window too. */
    public static function endsInAccount(FunnelDefinition $goal): bool
    {
        return $goal->order === FunnelOrder::InOrder && array_last($goal->steps)->type === FunnelStepType::Confirmed;
    }

    /**
     * For how many hours after a click its network can be told of it: while
     * the source counts the click, and the days an account confirmed has after
     * that — but no longer than the network keeps the click's ID.
     */
    public static function takes(FunnelDefinition $goal, int $attributionDays, ?int $clickIdHours): int
    {
        $hours = ($attributionDays + (self::endsInAccount($goal) ? UnconfirmedAccountsQuery::GRACE_DAYS : 0)) * 24;

        return $clickIdHours === null || $clickIdHours <= 0 ? $hours : min($hours, $clickIdHours);
    }

    public static function canStopAt(Funnel $goal, int $step): bool
    {
        return in_array($step, self::stops($goal), true);
    }
}
