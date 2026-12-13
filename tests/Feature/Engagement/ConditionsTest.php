<?php

use App\Enums\EngagementSignal;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionPreviewQuery;
use App\Queries\Engagement\EngagementConditionQuery;
use App\Support\Engagement\Conditions\ConditionPeriod;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\Conditions\EngagementCondition;
use App\Support\Engagement\EngagementSubject;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/*
 * Conditions (docs/architecture/engagement.md, "Conditions"): rows of a signal
 * counted one way against a threshold over the member's own days, matched all
 * or any, with rows of what must not be true — the one shape medals, quests
 * and challenges keep, checked against the member's facts.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    $this->member = User::factory()->create(['created_at' => '2026-12-01 09:00:00']);
});

function conditionMet(User $member, EngagementCondition $condition): bool
{
    return app(EngagementConditionQuery::class)->met($member, $condition, CarbonImmutable::now());
}

it('counts a signal against a threshold, all time and over the member own recent days', function () {
    foreach (range(1, 3) as $post) {
        engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post($post), "2026-12-0{$post} 10:00:00");
    }

    $atLeast = fn (int $value, array $period) => engagementCondition([['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => $value, 'period' => $period]]);

    expect(conditionMet($this->member, $atLeast(3, ['type' => 'all'])))->toBeTrue()
        ->and(conditionMet($this->member, $atLeast(4, ['type' => 'all'])))->toBeFalse()
        // The 1st, 2nd and 3rd are not in the last 7 days to the 10th.
        ->and(conditionMet($this->member, $atLeast(1, ['type' => 'rolling', 'days' => 7])))->toBeFalse()
        ->and(conditionMet($this->member, $atLeast(3, ['type' => 'signup', 'days' => 7])))->toBeTrue();
});

it('counts distinct days, posts, games and categories, the longest run of days, sums and bests', function () {
    foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-05'] as $index => $day) {
        engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post($index + 1), $day.' 10:00:00', filters: ['category' => (string) ($index % 2)]);
    }

    engagementFact($this->member, EngagementSignal::GamePoints, EngagementSubject::of('attempt', 1), value: 400, filters: ['game' => '7']);
    engagementFact($this->member, EngagementSignal::GamePoints, EngagementSubject::of('attempt', 2), value: 900, filters: ['game' => '8']);

    $counted = fn (string $signal, string $count) => app(EngagementConditionQuery::class)->count($this->member->id, ConditionRow::fromArray(['signal' => $signal, 'count' => $count, 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']]), '2026-12-10', '2026-12-01');

    foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-05'] as $day) {
        engagementFact($this->member, EngagementSignal::DayActive, EngagementSubject::theDay(), $day.' 10:00:00');
    }

    expect($counted('vote.cast', 'distinct_days'))->toBe(4)
        ->and($counted('vote.cast', 'distinct_posts'))->toBe(4)
        ->and($counted('vote.cast', 'distinct_categories'))->toBe(2)
        ->and($counted('day.active', 'streak'))->toBe(3)
        ->and($counted('game.points', 'sum'))->toBe(1300)
        ->and($counted('game.points', 'best'))->toBe(900);
});

it('judges accuracy only on enough rounds, and narrows by the details facts carry', function () {
    foreach (range(1, 10) as $round) {
        engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', $round), filters: ['game' => '7', 'round_type' => 'objective', 'outcome' => $round <= 9 ? 'right' : 'wrong']);
    }

    $accuracy = fn (int $sample) => engagementCondition([['signal' => 'round.answered', 'count' => 'accuracy', 'op' => 'gte', 'value' => 85, 'period' => ['type' => 'all'], 'filters' => ['round_type' => 'objective'], 'sample' => $sample]]);

    // 9 of 10 right is 90%, on 10 rounds.
    expect(conditionMet($this->member, $accuracy(10)))->toBeTrue()
        ->and(conditionMet($this->member, $accuracy(100)))->toBeFalse()
        ->and(conditionMet($this->member, engagementCondition([['signal' => 'round.answered', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all'], 'filters' => ['round_type' => 'crowd']]])))->toBeFalse();
});

it('counts within one play at a time, the best play counting', function () {
    foreach ([1 => 6, 2 => 4] as $attempt => $wrong) {
        foreach (range(1, $wrong) as $round) {
            engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', $attempt, 'round', $round), filters: ['game' => '7', 'round_type' => 'crowd', 'outcome' => 'wrong']);
        }
    }

    $inOnePlay = fn (int $value) => engagementCondition([['signal' => 'round.answered', 'count' => 'count', 'op' => 'gte', 'value' => $value, 'period' => ['type' => 'all'], 'filters' => ['outcome' => 'wrong'], 'per_play' => true]]);

    expect(conditionMet($this->member, $inOnePlay(6)))->toBeTrue()
        ->and(conditionMet($this->member, $inOnePlay(7)))->toBeFalse()
        // At most 4 wrong in one play: the second play is that play.
        ->and(conditionMet($this->member, engagementCondition([['signal' => 'round.answered', 'count' => 'count', 'op' => 'lte', 'value' => 4, 'period' => ['type' => 'all'], 'filters' => ['outcome' => 'wrong'], 'per_play' => true]])))->toBeTrue();
});

it('counts none only for a play of the row’s kind: no wrong crowd round needs crowd rounds', function () {
    $noWrongCrowd = engagementCondition([['signal' => 'round.answered', 'count' => 'count', 'op' => 'lte', 'value' => 0, 'period' => ['type' => 'all'], 'filters' => ['outcome' => 'wrong', 'round_type' => 'crowd'], 'per_play' => true]]);
    // A play of rounds with a right answer only, one of them wrong.
    engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', 1), filters: ['game' => '7', 'round_type' => 'objective', 'outcome' => 'wrong']);

    expect(conditionMet($this->member, $noWrongCrowd))->toBeFalse();

    engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 2, 'round', 1), filters: ['game' => '7', 'round_type' => 'crowd', 'outcome' => 'right']);

    expect(conditionMet($this->member, $noWrongCrowd))->toBeTrue();
});

it('reads no play of a row’s kind as nothing of it happened: no row of one play met, no exclusion of one either, in the preview too', function () {
    $noneWrong = ['signal' => 'round.answered', 'count' => 'count', 'op' => 'lte', 'value' => 0, 'period' => ['type' => 'all'], 'filters' => ['outcome' => 'wrong'], 'per_play' => true];
    $voted = ['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']];
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(1));
    $preview = app(EngagementConditionPreviewQuery::class);
    $excluded = engagementCondition([$voted, [...$noneWrong, 'op' => 'gte', 'value' => 3, 'not' => true]]);

    expect(conditionMet($this->member, engagementCondition([$noneWrong])))->toBeFalse()
        ->and($preview->matching(engagementCondition([$noneWrong]), CarbonImmutable::now()))->toBe(0)
        // Not three wrong in one game: never having played, they never did.
        ->and(conditionMet($this->member, $excluded))->toBeTrue()
        ->and($preview->matching($excluded, CarbonImmutable::now()))->toBe(1)
        ->and($preview->histogram(ConditionRow::fromArray([...$noneWrong, 'op' => 'gte', 'value' => 10]), CarbonImmutable::now()))->toBe([]);
});

it('holds a condition back on an exclusion of one play whose plays are all too short to judge yet, unlike one with no play', function () {
    $voted = ['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']];
    $poorPlay = ['signal' => 'round.answered', 'count' => 'accuracy', 'op' => 'lte', 'value' => 20, 'sample' => 5, 'period' => ['type' => 'all'], 'per_play' => true, 'not' => true];
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(1));

    expect(conditionMet($this->member, engagementCondition([$voted, $poorPlay])))->toBeTrue();

    // A play of three answers: short of the five a share is judged on.
    foreach ([1, 2, 3] as $round) {
        engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', $round), filters: ['game' => '7', 'round_type' => 'crowd', 'outcome' => 'wrong']);
    }

    expect(conditionMet($this->member, engagementCondition([$voted, $poorPlay])))->toBeFalse();
});

it('counts a play none of whose rounds match the row as a play counting none: a game with no wrong answer', function () {
    $noneWrong = engagementCondition([['signal' => 'round.answered', 'count' => 'count', 'op' => 'lte', 'value' => 0, 'period' => ['type' => 'all'], 'filters' => ['outcome' => 'wrong'], 'per_play' => true]]);
    engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', 1), filters: ['game' => '7', 'round_type' => 'crowd', 'outcome' => 'wrong']);

    expect(conditionMet($this->member, $noneWrong))->toBeFalse()
        ->and(app(EngagementConditionPreviewQuery::class)->matching($noneWrong, CarbonImmutable::now()))->toBe(0);

    // A second play, every round right.
    foreach ([1, 2] as $round) {
        engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 2, 'round', $round), filters: ['game' => '7', 'round_type' => 'crowd', 'outcome' => 'right']);
    }

    Cache::flush();

    expect(conditionMet($this->member, $noneWrong))->toBeTrue()
        ->and(app(EngagementConditionPreviewQuery::class)->matching($noneWrong, CarbonImmutable::now()))->toBe(1);
});

it('holds a condition back on a row of what must not be true that cannot be judged yet', function () {
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(1));
    engagementFact($this->member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', 1), filters: ['game' => '7', 'outcome' => 'wrong']);

    $condition = engagementCondition([
        ['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']],
        ['signal' => 'round.answered', 'count' => 'accuracy', 'op' => 'lte', 'value' => 40, 'period' => ['type' => 'all'], 'sample' => 20, 'not' => true],
    ]);

    expect(conditionMet($this->member, $condition))->toBeFalse();
});

it('starts the week on Monday, whatever the language of the request', function () {
    // Thursday the 10th: the week began on Monday the 7th.
    app()->setLocale('en_US');
    Carbon::setLocale('en_US');

    expect(ConditionPeriod::fromArray(['type' => 'week'])->days('2026-12-10', null))->toBe(['2026-12-07', '2026-12-10']);
});

it('matches all rows or any one, and never a row of what must not be true', function () {
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(1));
    engagementFact($this->member, EngagementSignal::PostSaved, EngagementSubject::post(1));

    $voted = ['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']];
    $commented = ['signal' => 'comment.kept', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all']];
    $saved = ['signal' => 'post.saved', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'all'], 'not' => true];

    expect(conditionMet($this->member, engagementCondition([$voted, $commented])))->toBeFalse()
        ->and(conditionMet($this->member, engagementCondition([$voted, $commented], 'any')))->toBeTrue()
        ->and(conditionMet($this->member, engagementCondition([$voted, $saved])))->toBeFalse();
});

it('says a condition in words', function () {
    $condition = engagementCondition([
        ['signal' => 'comment.kept', 'count' => 'count', 'op' => 'gte', 'value' => 25, 'period' => ['type' => 'all']],
        ['signal' => 'round.answered', 'count' => 'accuracy', 'op' => 'gte', 'value' => 85, 'period' => ['type' => 'rolling', 'days' => 30], 'filters' => ['round_type' => 'objective'], 'sample' => 100],
    ]);

    expect($condition->describe())->toBe('Comment kept after moderation (48 h): count at least 25, all time; and Round answered: accuracy, % at least 85%, in the last 30 days, Round type objective, out of at least 100.')
        ->and(EngagementCondition::fromArray($condition->toArray())->toArray())->toBe($condition->toArray());
});

it('refuses a row a signal cannot be counted or filtered by, and a condition of only what must not be true', function (array $data) {
    EngagementCondition::fromArray($data);
})->with([
    'a count the signal has not' => [['rows' => [['signal' => 'account.registered', 'count' => 'sum', 'op' => 'gte', 'value' => 1]]]],
    'a detail it does not carry' => [['rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'filters' => ['game' => '7']]]]],
    'accuracy with no sample' => [['rows' => [['signal' => 'round.answered', 'count' => 'accuracy', 'op' => 'gte', 'value' => 85]]]],
    'a share over 100' => [['rows' => [['signal' => 'round.answered', 'count' => 'accuracy', 'op' => 'gte', 'value' => 120, 'sample' => 5]]]],
    'one play of a vote' => [['rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'per_play' => true]]]],
    'only what must not be' => [['rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'not' => true]]]],
    'a season backwards' => [['rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'season', 'from' => '2026-12-31', 'to' => '2026-12-01']]]]],
    'no rows' => [['rows' => []]],
    'whether there is one, five times' => [['rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 5]]]],
    'a yes or no that is neither' => [['rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'not' => 'maybe']]]],
    'a day that is no day' => [['rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'season', 'from' => '2026-02-31', 'to' => '2026-03-31']]]]],
    'distinct posts of comments kept' => [['rows' => [['signal' => 'comment.kept', 'count' => 'distinct_posts', 'op' => 'gte', 'value' => 1]]]],
])->throws(InvalidArgumentException::class);

it('reads "false" as no, and keeps only what a period type reads', function () {
    $row = ConditionRow::fromArray(['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1, 'not' => 'false', 'period' => ['type' => 'all', 'days' => 7]]);

    expect($row->not)->toBeFalse()
        ->and($row->toArray()['period'])->toBe(['type' => 'all']);
});
