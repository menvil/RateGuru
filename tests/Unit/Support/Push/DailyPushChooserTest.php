<?php

use App\Enums\PushKind;
use App\Support\Push\DailyPushChooser;
use Carbon\CarbonImmutable;

/*
 * Which push a person gets today: the first kind due, in the order of
 * priority, among the kinds offered to them.
 */

function chooserFacts(array $facts = []): array
{
    return [...['newestWaitingVote' => null, 'lastVotesWaiting' => null, 'lastSeen' => null, 'comeBacksSinceSeen' => 0], ...$facts];
}

it('takes the first kind due in the order of priority', function () {
    $now = CarbonImmutable::parse('2026-12-12 19:00');
    $facts = chooserFacts(['newestWaitingVote' => $now->subDays(2), 'lastSeen' => $now->subDays(4)]);

    expect(DailyPushChooser::choose(PushKind::messages(), $facts, $now))->toBe(PushKind::VotesWaiting)
        ->and(DailyPushChooser::choose([PushKind::ComeBack, PushKind::TopOfDay], $facts, $now))->toBe(PushKind::ComeBack)
        ->and(DailyPushChooser::choose([PushKind::TopOfDay], chooserFacts(), $now))->toBe(PushKind::TopOfDay)
        ->and(DailyPushChooser::choose([PushKind::NewDuel, PushKind::Rematch], $facts, $now))->toBeNull();
});

it('tells a guest about waiting votes a day after the newest, once for it', function () {
    $now = CarbonImmutable::parse('2026-12-12 19:00');
    $votesOnly = [PushKind::VotesWaiting];

    expect(DailyPushChooser::choose($votesOnly, chooserFacts(['newestWaitingVote' => $now->subHours(23)]), $now))->toBeNull()
        ->and(DailyPushChooser::choose($votesOnly, chooserFacts(['newestWaitingVote' => $now->subDay()]), $now))->toBe(PushKind::VotesWaiting)
        ->and(DailyPushChooser::choose($votesOnly, chooserFacts(['newestWaitingVote' => $now->subDays(3), 'lastVotesWaiting' => $now->subDays(2)]), $now))->toBeNull()
        ->and(DailyPushChooser::choose($votesOnly, chooserFacts(['newestWaitingVote' => $now->subDays(2), 'lastVotesWaiting' => $now->subDays(3)]), $now))->toBe(PushKind::VotesWaiting);
});

it('asks someone away to come back after 3 days, once more after 7, and then never', function (int $daysAway, int $sentSinceSeen, bool $due) {
    $now = CarbonImmutable::parse('2026-12-12 19:00');

    expect(DailyPushChooser::choose([PushKind::ComeBack], chooserFacts(['lastSeen' => $now->subDays($daysAway), 'comeBacksSinceSeen' => $sentSinceSeen]), $now) === PushKind::ComeBack)->toBe($due);
})->with([
    'two days away' => [2, 0, false],
    'three days away' => [3, 0, true],
    'five days, told once' => [5, 1, false],
    'seven days, told once' => [7, 1, true],
    'twenty days, told twice' => [20, 2, false],
]);
