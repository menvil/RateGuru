<?php

use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Models\TrafficPostbackRule;
use App\Support\Traffic\Postbacks\GoalPostbackTally;

/** A postback of a goal, by its number: of a source, for one of its campaigns or every one. */
function tallyRule(int $id, int $source = 1, ?int $campaign = null, bool $enabled = true): TrafficPostbackRule
{
    return (new TrafficPostbackRule)->forceFill(['id' => $id, 'source_id' => $source, 'campaign_id' => $campaign, 'enabled' => $enabled]);
}

/** Clicks that brought it, of campaign 7 of source 1 where nothing else is said. */
function tallyClicks(int $clicks, array $of = []): array
{
    return ['source' => 1, 'campaign' => 7, 'rule' => null, 'skip' => null, 'status' => null, 'longAgo' => false, 'clicks' => $clicks, ...$of];
}

it('counts a click under the postback that was sent, whatever is on by now', function () {
    $tally = GoalPostbackTally::of([tallyRule(1), tallyRule(2, campaign: 7)], [
        tallyClicks(3, ['rule' => 1, 'status' => TrafficPostbackStatus::Delivered]),
        tallyClicks(2, ['rule' => 2, 'status' => TrafficPostbackStatus::Delivered]),
    ]);

    expect($tally->ofRule(1))->toMatchArray(['reached' => 3, 'sent' => 3])
        ->and($tally->ofRule(2))->toMatchArray(['reached' => 2, 'sent' => 2])
        ->and($tally->ofNone())->toBe([]);
});

it('counts a click none was sent of under the first postback that is for it: one on, and then its campaign’s own', function (array $rules, int $of) {
    $tally = GoalPostbackTally::of($rules, [tallyClicks(4, ['skip' => TrafficPostbackSkip::NoClickId])]);

    expect($tally->ofRule($of))->toMatchArray(['reached' => 4, 'notSent' => 4])
        ->and(array_sum(array_map(fn (TrafficPostbackRule $rule): int => $tally->ofRule($rule->id)['reached'], $rules)))->toBe(4);
})->with([
    'its campaign’s own' => fn () => [[tallyRule(1), tallyRule(2, campaign: 7)], 2],
    'the one that is on' => fn () => [[tallyRule(1), tallyRule(2, campaign: 7, enabled: false)], 1],
    'none of another campaign' => fn () => [[tallyRule(1, campaign: 8), tallyRule(2)], 2],
    'none of another source' => fn () => [[tallyRule(1, source: 2), tallyRule(2)], 2],
]);

it('keeps the clicks of a postback removed, or for another campaign by now, by their source', function () {
    $tally = GoalPostbackTally::of([tallyRule(1, campaign: 8)], [
        tallyClicks(2, ['status' => TrafficPostbackStatus::Delivered]),
        tallyClicks(1, ['rule' => 1, 'status' => TrafficPostbackStatus::Pending]),
        tallyClicks(5, ['source' => 3, 'longAgo' => true]),
    ]);

    expect($tally->ofRule(1)['reached'])->toBe(0)
        ->and($tally->ofNone())->toBe([
            1 => ['reached' => 3, 'sent' => 2, 'waiting' => 1, 'late' => 0, 'notSent' => 0, 'forgotten' => 0],
            3 => ['reached' => 5, 'sent' => 0, 'waiting' => 0, 'late' => 0, 'notSent' => 0, 'forgotten' => 5],
        ]);
});
