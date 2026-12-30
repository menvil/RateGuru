<?php

use App\Enums\TrafficCampaignDetail;
use App\Enums\TrafficChannel;
use App\Enums\TrafficCostUnit;
use App\Enums\TrafficEvent;
use App\Support\Traffic\Worth\TrafficStep;

it('names what is known of a campaign in a sentence, all of its targeting as one', function (array $details, string $words) {
    expect(TrafficCampaignDetail::inWords($details))->toBe($words);
})->with([
    'everything' => [TrafficCampaignDetail::cases(), 'name, targeting, bid and budget'],
    'some, in any order' => [[TrafficCampaignDetail::Countries, TrafficCampaignDetail::Name, TrafficCampaignDetail::Format], 'name, format and countries'],
    'the rest of it' => [TrafficCampaignDetail::besides([TrafficCampaignDetail::Countries, TrafficCampaignDetail::Name, TrafficCampaignDetail::Format]), 'devices, bid and budget'],
    'one' => [[TrafficCampaignDetail::Name], 'name'],
    'nothing' => [[], ''],
]);

it('gives every event but a goal of Funnels a column of its own, and lets twelve moments, the account and the visit settling be reported', function () {
    expect(array_map(fn (TrafficEvent $event): string => $event->column(), array_filter(TrafficEvent::cases(), fn (TrafficEvent $event): bool => $event !== TrafficEvent::FunnelGoal)))
        ->each->toMatch('/^[a-z_]+_at$/')
        ->and(array_map(fn (TrafficEvent $event): string => $event->value, TrafficEvent::postbackEvents()))->toBe([
            'opened', 'started', 'halfway', 'completed', 'goal', 'email', 'shared', 'replayed',
            'post_opened', 'post_voted', 'post_rated', 'feed_voted', 'account', 'settled',
        ])
        ->and(fn () => TrafficEvent::FunnelGoal->column())->toThrow(LogicException::class);
});

it('tells paid channels from unpaid ones', function () {
    expect(array_values(array_map(fn (TrafficChannel $channel): string => $channel->value, array_filter(TrafficChannel::cases(), fn (TrafficChannel $channel): bool => $channel->isPaid()))))
        ->toBe(['network', 'placement']);
});

it('prices a click from a price per thousand', function () {
    expect(TrafficCostUnit::Cpm->divisor())->toBe(1000)->and(TrafficCostUnit::Click->divisor())->toBe(1);
});

it('names the rounds of a game, the last one being the finished game', function () {
    expect(TrafficStep::all(5))->toBe([
        'opened', 'started', 'round_1', 'round_2', 'round_3', 'round_4', 'completed',
        'email', 'shared', 'replayed', 'next_game', 'page', 'feed',
        'post_opened', 'post_voted', 'post_rated', 'feed_voted',
        'signup', 'account', 'login',
    ])->and(TrafficStep::round(5, 5))->toBe('completed')
        ->and(TrafficStep::round(2, 5))->toBe('round_2');
});

it('puts halfway at the middle round, whatever the length of the game', function (int $rounds, string $step) {
    expect(TrafficStep::halfway($rounds))->toBe($step)
        ->and(TrafficStep::ofEvent(TrafficEvent::Halfway, $rounds))->toBe($step);
})->with([
    [1, 'completed'],
    [2, 'round_1'],
    [3, 'round_2'],
    [5, 'round_3'],
    [8, 'round_4'],
]);

it('gives no step to the goal, the sign-up form, the bonuses or an account activated', function () {
    expect(TrafficStep::ofEvent(TrafficEvent::Goal, 5))->toBeNull()
        ->and(TrafficStep::ofEvent(TrafficEvent::SignupForm, 5))->toBeNull()
        ->and(TrafficStep::ofEvent(TrafficEvent::PostPublished, 5))->toBeNull()
        ->and(TrafficStep::ofEvent(TrafficEvent::Activated, 5))->toBeNull()
        ->and(TrafficEvent::Activated->canPostBack())->toBeFalse()
        ->and(TrafficStep::ofEvent(TrafficEvent::Started, 5))->toBe('started');
});

it('gives no step and no postback to the registration steps, which are counted only', function (TrafficEvent $event) {
    expect(TrafficStep::ofEvent($event, 5))->toBeNull()
        ->and($event->canPostBack())->toBeFalse()
        ->and($event->column())->toBe($event->value.'_at');
})->with([
    'the sign-in dialog opened' => TrafficEvent::AuthOpened,
    'the registration form seen' => TrafficEvent::RegisterForm,
    'Google or Facebook started' => TrafficEvent::SocialStarted,
    'the email form sent' => TrafficEvent::SignupSubmitted,
    'a sign-up refused' => TrafficEvent::SignupRefused,
]);
