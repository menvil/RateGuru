<?php

use App\Enums\FunnelStepType;
use App\Enums\TrafficDevice;
use App\Support\Analytics\Funnels\FunnelAudience;
use App\Support\Analytics\Funnels\FunnelFigures;
use App\Support\Analytics\Funnels\FunnelNames;
use App\Support\Analytics\Funnels\FunnelStep;
use App\Support\Analytics\Funnels\FunnelWords;

/*
 * What a funnel counts, said in words: each step with what it is narrowed to,
 * and who enters — by the names of today, by its number whatever has none —
 * and the figures the words stand beside: a share only of those whose time is
 * over, none of too few, too early while everyone still has time.
 */

beforeEach(fn () => $this->words = new FunnelWords(new FunnelNames(
    posts: [7 => 'A quiet lake'],
    games: [4 => 'Autumn duels'],
    versions: [9 => 'V3'],
    medals: [3 => ['name' => 'Regular', 'levels' => [2 => 'Silver']]],
    sources: [12 => 'PopAds'],
    campaigns: [31 => 'US popunder'],
    flowSteps: ['k1' => 'Email · V3'],
)));

it('says a step in a line', function (FunnelStepType $type, array $refinement, string $line) {
    expect($this->words->line(FunnelStep::of($type, $refinement)))->toBe($line);
})->with([
    [FunnelStepType::Landed, [], 'Landed'],
    [FunnelStepType::CameBack, [], 'Came back: any later day'],
    [FunnelStepType::CameBack, ['from_day' => 1, 'to_day' => 1], 'Came back: the next day'],
    [FunnelStepType::CameBack, ['to_day' => 7], 'Came back: within 7 days'],
    [FunnelStepType::CameBack, ['from_day' => 7, 'to_day' => 7], 'Came back: on day 7'],
    [FunnelStepType::CameBack, ['from_day' => 7], 'Came back: day 7 or later'],
    [FunnelStepType::CameBack, ['from_day' => 2, 'to_day' => 9], 'Came back: day 2 to 9'],
    [FunnelStepType::PostOpened, ['post' => 7], 'Opened a post: #7 A quiet lake'],
    [FunnelStepType::PostOpened, ['post' => 8], 'Opened a post: post #8'],
    [FunnelStepType::Voted, ['times' => 3], 'Voted: on 3 posts'],
    [FunnelStepType::MedalEarned, [], 'Earned a medal: any'],
    [FunnelStepType::MedalEarned, ['medal' => 3, 'level' => 2], 'Earned a medal: Regular · Silver or higher'],
    [FunnelStepType::MedalEarned, ['medal' => 5, 'level' => 2], 'Earned a medal: medal #5 · level 2 or higher'],
    [FunnelStepType::AfterResult, ['did' => 'share', 'game' => 4], 'After the result: shared the result · Autumn duels'],
    [FunnelStepType::FlowStep, ['key' => 'k1', 'game' => 4, 'version' => 9], 'Saw a step of the flow: Email · V3 · Autumn duels · V3'],
    [FunnelStepType::FlowStep, ['key' => 'k2', 'game' => 5], 'Saw a step of the flow: step k2 · game #5'],
]);

it('says who enters', function (array $audience, string $who) {
    expect($this->words->who(FunnelAudience::fromArray($audience)))->toBe($who);
})->with([
    [[], 'Everyone'],
    [['traffic' => 'paid', 'new_only' => true], 'Paid traffic · New visitors only'],
    [['source' => 'paid:12', 'campaign' => 'paid:31'], 'PopAds · US popunder'],
    [['device' => TrafficDevice::cases()[0]->value, 'country' => 'DE', 'landing' => 'post', 'landing_id' => 7], TrafficDevice::cases()[0]->label().' · Germany · Landed on #7 A quiet lake'],
    [['landing' => 'game'], 'Landed on a game'],
    [['landing' => 'feed'], 'Landed on the home feed'],
]);

it('gives a share only of those whose time is over, and only of enough of them', function () {
    $figures = new FunnelFigures([100, 60, 30], [40, 25, 10], 60, [null, 60, 90], [0, 35, 60]);

    expect($figures->converted())->toBe(30)
        ->and($figures->conversion())->toBe(0.25)
        ->and($figures->conversion(41))->toBeNull()
        ->and($figures->isTooEarly())->toBeFalse()
        ->and(FunnelFigures::fromArray($figures->toArray()))->toEqual($figures);

    expect((new FunnelFigures([5, 1], [0, 0], 5, [null, 10]))->isTooEarly())->toBeTrue()
        ->and((new FunnelFigures([0, 0], [0, 0], 0, [null, null]))->isTooEarly())->toBeFalse();
});
