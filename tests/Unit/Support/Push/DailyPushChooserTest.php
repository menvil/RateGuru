<?php

use App\Enums\PushKind;
use App\Queries\Push\DailyPushFactsQuery;
use App\Support\Push\DailyPushChooser;
use Carbon\CarbonImmutable;

/*
 * Which push a person gets today: the first kind due, in the order of
 * priority, among the kinds offered to them.
 */

function chooserFacts(array $facts = []): array
{
    return [...['newestWaitingVote' => null, 'lastVotesWaiting' => null, 'lastSeen' => null, 'comeBacksSinceSeen' => 0, 'lastComeBack' => null], ...$facts];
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

it('asks someone away to come back after 3 days, once more after 7, and then never', function (int $daysAway, int $sentSinceSeen, ?int $lastToldDaysAgo, bool $due) {
    $now = CarbonImmutable::parse('2026-12-12 19:00');
    $facts = chooserFacts(['lastSeen' => $now->subDays($daysAway), 'comeBacksSinceSeen' => $sentSinceSeen, 'lastComeBack' => $lastToldDaysAgo === null ? null : $now->subDays($lastToldDaysAgo)]);

    expect(DailyPushChooser::choose([PushKind::ComeBack], $facts, $now) === PushKind::ComeBack)->toBe($due);
})->with([
    'two days away' => [2, 0, null, false],
    'three days away' => [3, 0, null, true],
    'five days away, told once: not a week yet' => [5, 1, 2, false],
    'seven days, told once four days ago' => [7, 1, 4, true],
    'twenty days, told twice' => [20, 2, 13, false],
    'eleven days away, told the evening before' => [11, 1, 1, false],
    'fourteen days away, told four evenings before' => [14, 1, 4, true],
    // Longer away than the history read: whatever it holds, nobody is asked again.
    'thirty days away, told nothing the history holds' => [30, 0, null, false],
    'sixty-three days away, the first come-back out of the history' => [63, 1, 56, false],
]);

it('reads a history long enough to count every come-back since the person was last seen', function () {
    expect(DailyPushFactsQuery::HISTORY_DAYS)->toBeGreaterThanOrEqual(DailyPushChooser::COME_BACK_UNTIL_DAYS);
});

it('waits four evenings between the two come-backs, wherever in the evening each is planned', function () {
    $first = CarbonImmutable::parse('2026-12-08 19:00');
    $choose = fn (CarbonImmutable $now): ?PushKind => DailyPushChooser::choose([PushKind::ComeBack], chooserFacts(['lastSeen' => $first->subDays(10), 'comeBacksSinceSeen' => 1, 'lastComeBack' => $first]), $now);

    // Three evenings on, at the latest the evening's planning runs: too soon.
    expect($choose($first->addDays(3)->addHours(2)))->toBeNull()
        // Four evenings on, at the earliest it runs: due — and with the first sent late that evening, still due.
        ->and($choose($first->addDays(4)->subHour()))->toBe(PushKind::ComeBack)
        ->and(DailyPushChooser::choose([PushKind::ComeBack], chooserFacts(['lastSeen' => $first->subDays(10), 'comeBacksSinceSeen' => 1, 'lastComeBack' => $first->addHours(2)]), $first->addDays(4)->subHour()))->toBe(PushKind::ComeBack);
});
