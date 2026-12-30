<?php

use App\Enums\TrafficEvent;
use App\Enums\TrafficPostbackOutcome;
use App\Enums\TrafficPostbackSkip;
use App\Enums\TrafficPostbackStatus;
use App\Support\Traffic\Postbacks\PostbackPlanner;
use App\Support\Traffic\Postbacks\PostbackResponse;
use App\Support\Traffic\Postbacks\PostbackSchedule;
use App\Support\Traffic\Postbacks\PostbackTemplate;
use App\Support\Traffic\Postbacks\PostbackUrl;
use Carbon\CarbonImmutable;

const EXO_RULES = ['rules' => [
    ['outcome' => 'ok', 'match' => 'equals', 'text' => 'OK'],
    ['outcome' => 'duplicate', 'match' => 'contains', 'text' => 'already been notified'],
    ['outcome' => 'rejected', 'match' => 'contains', 'text' => 'Tag is invalid'],
], 'otherwise' => 'retry'];

it('fills in an address, each value encoded, the click ID left for the moment of sending', function () {
    $url = PostbackUrl::render('https://pb.example.com/c?id={click_id}&v={value}&g={game}&z={param:zone}&x={param:none}', ['value' => '0.05', 'game' => 'trust your taste', 'param:zone' => 'a&b']);

    expect($url)->toBe('https://pb.example.com/c?id={click_id}&v=0.05&g=trust%20your%20taste&z=a%26b&x=')
        ->and(PostbackUrl::withClickId($url, 'ab/c'))->toBe('https://pb.example.com/c?id=ab%2Fc&v=0.05&g=trust%20your%20taste&z=a%26b&x=');
});

it('says why a conversion is not told to its network, or until when it is tried', function () {
    $arrived = CarbonImmutable::parse('2026-11-10 12:00:00');
    $holds = $arrived->addDays(2);
    $plan = fn (...$changes) => PostbackPlanner::plan(...[
        'event' => TrafficEvent::Started, 'known' => false, 'sourceActive' => true, 'hasClickId' => true, 'arrivedAt' => $arrived, 'holdsUntil' => $holds,
        'clickIdTtlHours' => 48, 'accountGraceDays' => 7, 'ruleIds' => [4, 5], 'occurredAt' => $arrived->addHour(), 'now' => $arrived->addHour(), ...$changes,
    ]);

    expect($plan()['rules'])->toBe([4, 5])
        ->and($plan()['expires_at']->toDateTimeString())->toBe('2026-11-11 13:00:00')
        ->and($plan(now: $arrived->addHours(40))['expires_at']->toDateTimeString())->toBe('2026-11-12 12:00:00')
        ->and($plan(ruleIds: [])['skip'])->toBe(TrafficPostbackSkip::NoRule)
        // Rules are on, but the settled visit got as far as none of them asks.
        ->and($plan(event: TrafficEvent::Settled, ruleIds: [], tooShallow: true)['skip'])->toBe(TrafficPostbackSkip::TooShallow)
        ->and($plan(known: true)['skip'])->toBe(TrafficPostbackSkip::KnownVisitor)
        ->and($plan(sourceActive: false)['skip'])->toBe(TrafficPostbackSkip::SourceInactive)
        ->and($plan(hasClickId: false)['skip'])->toBe(TrafficPostbackSkip::NoClickId)
        ->and($plan(occurredAt: $holds->addMinute())['skip'])->toBe(TrafficPostbackSkip::WindowClosed)
        ->and($plan(event: TrafficEvent::Account, clickIdTtlHours: null, occurredAt: $holds->addDays(3))['skip'])->toBeNull()
        // A flow goal that is the account is the account: confirmed after the click's window, still told.
        ->and($plan(event: TrafficEvent::Goal, clickIdTtlHours: null, occurredAt: $holds->addDays(3), accountStep: true)['skip'])->toBeNull()
        ->and($plan(event: TrafficEvent::Goal, clickIdTtlHours: null, occurredAt: $holds->addDays(3))['skip'])->toBe(TrafficPostbackSkip::WindowClosed)
        ->and($plan(occurredAt: $arrived->addHours(47), clickIdTtlHours: 24)['skip'])->toBe(TrafficPostbackSkip::ClickIdExpired)
        ->and($plan(ruleIds: [])['skip'])->toBe(TrafficPostbackSkip::NoRule);
});

it('reads what a network’s answer means', function (int $status, string $body, ?array $rules, TrafficPostbackOutcome $outcome) {
    expect(PostbackResponse::outcome($status, $body, $rules))->toBe($outcome);
})->with([
    'any 2xx, no rules' => [204, '', null, TrafficPostbackOutcome::Ok],
    'ExoClick OK' => [200, " ok\n", EXO_RULES, TrafficPostbackOutcome::Ok],
    'ExoClick had it' => [200, 'Conversion has already been notified', EXO_RULES, TrafficPostbackOutcome::Duplicate],
    'ExoClick refused' => [200, 'ERROR: Tag is invalid', EXO_RULES, TrafficPostbackOutcome::Rejected],
    'ExoClick says nothing known' => [200, 'Something else', EXO_RULES, TrafficPostbackOutcome::HttpError],
    'refused' => [404, '', null, TrafficPostbackOutcome::Rejected],
    'too many' => [429, '', null, TrafficPostbackOutcome::HttpError],
    'timed out' => [408, '', null, TrafficPostbackOutcome::HttpError],
    'a redirect' => [302, '', null, TrafficPostbackOutcome::HttpError],
    'down' => [503, '', null, TrafficPostbackOutcome::HttpError],
]);

it('tries again after 1, 5 and 30 minutes, 2 and 9 hours, then gives up', function () {
    $now = CarbonImmutable::parse('2026-11-17 12:00:00');
    $retry = fn (int $attempts, ?CarbonImmutable $expires = null) => PostbackSchedule::after(TrafficPostbackOutcome::HttpError, $attempts, $expires, $now);

    expect(array_map(fn (int $attempt) => $retry($attempt)['run_after']->diffInSeconds($now, true), [1, 2, 3, 4, 5]))->toBe([60.0, 300.0, 1800.0, 7200.0, 32400.0])
        ->and($retry(6)['status'])->toBe(TrafficPostbackStatus::Failed)
        ->and($retry(5, $now->addHour())['status'])->toBe(TrafficPostbackStatus::Expired)
        ->and(PostbackSchedule::after(TrafficPostbackOutcome::Duplicate, 1, null, $now)['status'])->toBe(TrafficPostbackStatus::Delivered)
        ->and(PostbackSchedule::after(TrafficPostbackOutcome::Rejected, 1, null, $now)['status'])->toBe(TrafficPostbackStatus::Failed)
        ->and(PostbackResponse::excerpt("line\none\x07".str_repeat('x', 400)))->toHaveLength(255);
});

it('reads an error a network names only in a header', function () {
    $popads = ['rules' => [['outcome' => 'rejected', 'match' => 'header', 'text' => 'X-PopAds-EC']], 'otherwise' => 'ok'];

    expect(PostbackResponse::outcome(200, '', $popads, ['x-popads-ec' => '4']))->toBe(TrafficPostbackOutcome::Rejected)
        ->and(PostbackResponse::outcome(200, '', $popads, ['x-popads-ec' => ' ']))->toBe(TrafficPostbackOutcome::Ok)
        ->and(PostbackResponse::outcome(200, '', $popads))->toBe(TrafficPostbackOutcome::Ok);
});

it('keeps an answer that is not text as its size, so the log can always hold it', function () {
    $pixel = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');

    expect(PostbackResponse::excerpt($pixel))->toBe('[not text: 43 bytes]')
        ->and(PostbackResponse::excerpt("caf\xE9 ok"))->toBe('[not text: 7 bytes]')
        ->and(PostbackResponse::excerpt($pixel, 'X-PopAds-EC: 4 '))->toBe('X-PopAds-EC: 4 [not text: 43 bytes]')
        ->and(PostbackResponse::excerpt("OK\n"))->toBe('OK')
        // A header a rule reads is kept as text too, whatever bytes the network put in it.
        ->and(PostbackResponse::excerpt('OK', "X-PopAds-EC: caf\xE9 "))->toBe('X-PopAds-EC: caf? OK')
        ->and(mb_check_encoding(PostbackResponse::excerpt('OK', "X-PopAds-EC: caf\xE9 "), 'UTF-8'))->toBeTrue();
});

it('finds the switched-on rules that report to the same goal of the network', function (array $rules, array $shared) {
    expect(PostbackTemplate::sharedGoals($rules))->toBe($shared);
})->with([
    'one address, two events' => [[
        ['event' => 'opened', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://s.magsrv.com/tag.php?goal=abc&tag={click_id}&value={value}'],
        ['event' => 'completed', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://s.magsrv.com/tag.php?tag={click_id}&goal=abc&value={value_total}'],
    ], [[0, 1]]],
    'a goal each, typed in' => [[
        ['event' => 'opened', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://s.magsrv.com/tag.php?goal=abc&tag={click_id}'],
        ['event' => 'completed', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://s.magsrv.com/tag.php?goal=def&tag={click_id}'],
    ], []],
    'a goal each, through {goal_code}' => [[
        ['event' => 'opened', 'goal_code' => 'abc', 'enabled' => true, 'url_template' => 'https://s.magsrv.com/tag.php?goal={goal_code}&tag={click_id}'],
        ['event' => 'completed', 'goal_code' => 'def', 'enabled' => true, 'url_template' => 'https://s.magsrv.com/tag.php?goal={goal_code}&tag={click_id}'],
    ], []],
    'goals told apart only by a plus and a space' => [[
        ['event' => 'opened', 'goal_code' => 'signup+verified', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?goal={goal_code}&id={click_id}'],
        ['event' => 'completed', 'goal_code' => 'signup verified', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?goal={goal_code}&id={click_id}'],
    ], []],
    'the event names the goal' => [[
        ['event' => 'opened', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}&event={event}'],
        ['event' => 'account', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}&event={event}'],
    ], []],
    'a goal of Funnels for each of two campaigns' => [[
        ['event' => 'funnel_goal', 'campaign_id' => '1', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}'],
        ['event' => 'funnel_goal', 'campaign_id' => '2', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}'],
    ], []],
    'a goal of Funnels for one campaign, and what every click does' => [[
        ['event' => 'funnel_goal', 'campaign_id' => '1', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}'],
        ['event' => 'funnel_goal', 'campaign_id' => '2', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}'],
        ['event' => 'account', 'campaign_id' => '', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://pb.example.com/c?id={click_id}'],
    ], [[0, 1, 2]]],
    'one of them is off' => [[
        ['event' => 'opened', 'goal_code' => '', 'enabled' => false, 'url_template' => 'https://serve.popads.net/cpixel.php?s2s=1&aid=1&id={click_id}&value={value}'],
        ['event' => 'account', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://serve.popads.net/cpixel.php?s2s=1&aid=1&id={click_id}&value={value}'],
    ], []],
    'three on one address, one apart' => [[
        ['event' => 'opened', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://serve.popads.net/cpixel.php?s2s=1&aid=1&id={click_id}&value={value}'],
        ['event' => 'halfway', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://Serve.PopAds.net/cpixel.php?aid=1&s2s=1&id={click_id}'],
        ['event' => 'completed', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://other.example.com/pb?id={click_id}'],
        ['event' => 'account', 'goal_code' => '', 'enabled' => true, 'url_template' => 'https://serve.popads.net/cpixel.php?s2s=1&aid=1&id={click_id}&value={value_total}'],
    ], [[0, 1, 3]]],
]);
