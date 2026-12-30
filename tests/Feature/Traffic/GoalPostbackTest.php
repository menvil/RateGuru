<?php

use App\Enums\BuiltInGoal;
use App\Enums\TrafficEvent;
use App\Models\Funnel;
use App\Models\TrafficPostbackRule;
use App\Support\Traffic\Postbacks\GoalPostback;
use Illuminate\Support\Collection;

/*
 * Whether a network is told of a goal of Analytics → Funnels for a campaign:
 * by the postbacks that are on, and by those an editor has so far.
 */

/** A goal as it is kept, by its ID. */
function goalKept(int $id, array $attributes = []): Funnel
{
    return (new Funnel)->forceFill(['id' => $id, 'name' => 'Goal '.$id, ...$attributes]);
}

it('says what a campaign’s network is told of', function (array $rules, string $told) {
    $on = new Collection(array_map(fn (array $rule): TrafficPostbackRule => (new TrafficPostbackRule)->forceFill(['event' => $rule[0], 'goal_id' => $rule[1] ?? null, 'campaign_id' => $rule[2] ?? null]), $rules));

    expect(GoalPostback::toldOf(goalKept(5, ['built_in' => BuiltInGoal::Account]), 34, $on))->toBe($told);
})->with([
    'nothing on' => [[], 'nothing'],
    'the goal, for every campaign' => [[[TrafficEvent::FunnelGoal, 5]], 'goal'],
    'the goal, for this campaign' => [[[TrafficEvent::FunnelGoal, 5, 34]], 'goal'],
    'the goal, for another campaign' => [[[TrafficEvent::FunnelGoal, 5, 35]], 'nothing'],
    'another goal' => [[[TrafficEvent::FunnelGoal, 6]], 'nothing'],
    'whatever goal each game has' => [[[TrafficEvent::Goal]], 'game'],
    'both' => [[[TrafficEvent::Goal], [TrafficEvent::FunnelGoal, 5]], 'goal'],
    'the site’s own milestone, which is the goal' => [[[TrafficEvent::Goal], [TrafficEvent::Account]], 'goal'],
]);

it('takes the site’s own milestone for no other goal', function () {
    $account = new Collection([(new TrafficPostbackRule)->forceFill(['event' => TrafficEvent::Account])]);

    expect(GoalPostback::toldOf(goalKept(5), 34, $account))->toBe('nothing');
});

it('finds the postback an editor has of a goal, on or off', function (array $draft, bool $archived, ?int $campaign, bool $is) {
    $drafts = [['event' => 'settled', 'goal_id' => '', 'campaign_id' => ''], ['goal_id' => '', 'campaign_id' => '', 'enabled' => false, ...$draft]];

    expect(GoalPostback::isAmong($drafts, goalKept(5, ['archived_at' => $archived ? now() : null]), $campaign))->toBe($is);
})->with([
    'of every campaign' => [['event' => 'funnel_goal', 'goal_id' => '5'], false, 34, true],
    'of this campaign' => [['event' => 'funnel_goal', 'goal_id' => '5', 'campaign_id' => '34'], false, 34, true],
    'of another campaign' => [['event' => 'funnel_goal', 'goal_id' => '5', 'campaign_id' => '35'], false, 34, false],
    'of one campaign, where it is asked for all' => [['event' => 'funnel_goal', 'goal_id' => '5', 'campaign_id' => '34'], false, null, false],
    'of another campaign, the goal archived' => [['event' => 'funnel_goal', 'goal_id' => '5', 'campaign_id' => '35'], true, 34, true],
    'of another goal' => [['event' => 'funnel_goal', 'goal_id' => '6'], false, 34, false],
    'of an event chosen of nothing yet' => [['event' => '', 'goal_id' => '5'], false, 34, false],
]);
