<?php

use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Models\User;
use App\Queries\Engagement\EngagementConditionPreviewQuery;
use App\Support\Engagement\Conditions\ConditionRow;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * The condition editor's preview (EngagementConditionPreviewQuery): about how
 * many members meet a condition now, and how a row's values spread — counted
 * for every member at once, in one grouped read where one figure will do.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    // Three members who voted 1, 3 and 6 times, and one who never did.
    $this->voters = collect([1, 3, 6])->map(function (int $votes): User {
        $member = User::factory()->create(['created_at' => '2026-12-01 09:00:00']);

        foreach (range(1, $votes) as $post) {
            engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post), "2026-12-0{$post} 10:00:00");
        }

        return $member;
    });
    $this->idle = User::factory()->create();
    // Staff are no members to count.
    User::factory()->admin()->create();
});

function votesRow(string $op, int $value, array $period = ['type' => 'all']): array
{
    return ['signal' => 'vote.cast', 'count' => 'count', 'op' => $op, 'value' => $value, 'period' => $period];
}

it('counts the members who meet a condition, in one grouped read a row where one figure will do', function () {
    $preview = app(EngagementConditionPreviewQuery::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    $matching = $preview->matching(engagementCondition([votesRow('gte', 3)]), CarbonImmutable::now());

    // The members, and the votes grouped by member.
    expect(DB::getQueryLog())->toHaveCount(2)
        ->and($matching)->toBe(2)
        ->and($preview->members())->toBe(4);
});

it('reads what a row counts once whatever its threshold, comparing a new threshold in memory', function () {
    app(EngagementConditionPreviewQuery::class)->matching(engagementCondition([votesRow('gte', 3)]), CarbonImmutable::now());
    DB::flushQueryLog();
    DB::enableQueryLog();

    $matching = app(EngagementConditionPreviewQuery::class)->matching(engagementCondition([votesRow('gte', 6)]), CarbonImmutable::now());

    // The members alone: the votes are held from the first threshold.
    expect(DB::getQueryLog())->toHaveCount(1)
        ->and($matching)->toBe(1);
});

it('spreads only members values, as it counts who matches among members', function () {
    $this->voters[2]->forceFill(['role' => UserRole::Moderator])->save();

    expect(collect(app(EngagementConditionPreviewQuery::class)->histogram(ConditionRow::fromArray(votesRow('gte', 1)), CarbonImmutable::now()))->sum('members'))->toBe(2);
});

it('counts the members with none where none meets the row too', function () {
    // At most 1 vote: the member with 1, and the one with none.
    expect(app(EngagementConditionPreviewQuery::class)->matching(engagementCondition([votesRow('lte', 1)]), CarbonImmutable::now()))->toBe(2);
});

it('matches all rows or any, and leaves out the members a row of what must not be true is true of', function () {
    $preview = app(EngagementConditionPreviewQuery::class);
    engagementFact($this->voters[0], EngagementSignal::PostSaved, EngagementSubject::post(1));
    $saved = ['signal' => 'post.saved', 'count' => 'first', 'op' => 'gte', 'value' => 1];

    expect($preview->matching(engagementCondition([votesRow('gte', 6), $saved], 'any'), CarbonImmutable::now()))->toBe(2)
        ->and($preview->matching(engagementCondition([votesRow('gte', 6), $saved]), CarbonImmutable::now()))->toBe(0)
        ->and($preview->matching(engagementCondition([votesRow('gte', 1), [...$saved, 'not' => true]]), CarbonImmutable::now()))->toBe(2);
});

it('counts from the facts where a row needs them, the first days after sign-up each member own', function () {
    // The first 3 days after signing up on the 1st: the votes of the 1st to the 3rd.
    $signup = engagementCondition([votesRow('gte', 3, ['type' => 'signup', 'days' => 3])]);
    $days = engagementCondition([['signal' => 'vote.cast', 'count' => 'distinct_posts', 'op' => 'gte', 'value' => 6]]);

    expect(app(EngagementConditionPreviewQuery::class)->matching($signup, CarbonImmutable::now()))->toBe(2)
        ->and(app(EngagementConditionPreviewQuery::class)->matching($days, CarbonImmutable::now()))->toBe(1);
});

it('spreads a row values in steps among the members who have any', function () {
    $histogram = app(EngagementConditionPreviewQuery::class)->histogram(ConditionRow::fromArray(votesRow('gte', 1)), CarbonImmutable::now());

    expect($histogram)->toBe([
        ['label' => '1', 'from' => 1, 'to' => 1, 'members' => 1],
        ['label' => '2–4', 'from' => 2, 'to' => 4, 'members' => 1],
        ['label' => '5–9', 'from' => 5, 'to' => 9, 'members' => 1],
    ])->and(app(EngagementConditionPreviewQuery::class)->histogram(ConditionRow::fromArray(['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1]), CarbonImmutable::now()))->toBe([]);
});
