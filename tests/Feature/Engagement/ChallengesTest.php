<?php

use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\JoinChallengeAction;
use App\Actions\Engagement\OfferChallengesAction;
use App\Actions\Engagement\SaveEngagementMedalAction;
use App\Actions\Engagement\SaveEngagementQuestAction;
use App\Actions\Engagement\SettleChallengesAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotJoinChallengeException;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeEntry;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementQuest;
use App\Models\EngagementStreak;
use App\Models\EngagementXpEntry;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

/**
 * Challenges (docs/architecture/engagement.md, "Challenges"): who one is for and
 * who is kept out to measure it against, joining with its rules accepted, the
 * seats its prizes and overbooking leave, its tasks counted from the day a
 * member joined, the reward and the prize — while one is left — and members
 * out of time.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    // Thursday, 10 December 2026.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->member = User::factory()->create(['signup_country' => 'US', 'created_at' => '2026-11-01 10:00:00']);
});

/** A live challenge taking entries this December: two votes in a member's days in it, for 100 XP. */
function liveChallenge(array $more = []): EngagementChallenge
{
    static $made = 0;
    $made++;

    return EngagementChallenge::query()->create([
        'key' => "challenge-{$made}",
        'name' => "Challenge {$made}",
        'status' => EngagementChallenge::LIVE,
        'opens_at' => '2026-12-01 00:00:00',
        'closes_at' => '2026-12-31 00:00:00',
        'days' => 7,
        'audience' => ['who' => EngagementChallenge::EVERYONE, 'countries' => []],
        'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 2, ['type' => 'joined'])]],
        'rewards' => [['type' => 'xp', 'xp' => 100]],
        'prizes' => 0,
        ...$more,
    ]);
}

/** A member joins a challenge now, its rules accepted. */
function joinChallenge(User $member, EngagementChallenge $challenge): EngagementChallengeEntry
{
    return app(JoinChallengeAction::class)->handle($member, $challenge, true, CarbonImmutable::now());
}

function challengeEntry(User $member, EngagementChallenge $challenge): EngagementChallengeEntry
{
    return EngagementChallengeEntry::query()->where('challenge_id', $challenge->id)->where('user_id', $member->id)->sole();
}

it('shows a member the challenges taking entries that are for them, entered once, and keeps its control group out the same way every time', function () {
    $open = liveChallenge(['control' => 50]);
    liveChallenge(['status' => EngagementChallenge::DRAFT]);
    liveChallenge(['opens_at' => '2027-01-01 00:00:00', 'closes_at' => null]);
    $members = User::factory()->count(20)->create();
    $offer = fn (User $member): array => app(OfferChallengesAction::class)->handle($member, CarbonImmutable::now());

    foreach ($members as $member) {
        $offer($member);
        $offer($member);
    }

    $groups = EngagementChallengeEntry::query()->orderBy('user_id')->pluck('group', 'user_id');

    expect(EngagementChallengeEntry::query()->where('challenge_id', $open->id)->count())->toBe(20)
        ->and(EngagementChallengeEntry::query()->where('challenge_id', '!=', $open->id)->exists())->toBeFalse()
        // Kept out by the same rule every time it is asked.
        ->and($groups->all())->toBe($members->sortBy('id')->mapWithKeys(fn (User $member): array => [$member->id => $open->keepsOut($member->id) ? 'control' : 'shown'])->all())
        ->and($groups->unique()->sort()->values()->all())->toBe(['control', 'shown'])
        // A member kept out is shown nothing.
        ->and($offer($members->first(fn (User $member): bool => $open->keepsOut($member->id))))->toBe([]);
});

it('is for a confirmed member who signed up in one of its countries and is one it is for: new since it opened, or away its days', function () {
    $us = liveChallenge(['audience' => ['who' => 'everyone', 'countries' => ['US', 'CA']]]);
    $new = liveChallenge(['audience' => ['who' => 'new', 'countries' => []]]);
    $away = liveChallenge(['audience' => ['who' => 'away', 'away_days' => 30, 'countries' => []]]);
    $shown = fn (User $member): array => array_map(fn (EngagementChallengeEntry $entry): string => $entry->challenge->key, app(OfferChallengesAction::class)->handle($member, CarbonImmutable::now()));

    // Signed up in November, active ten days ago.
    engagementFact($this->member, EngagementSignal::DayActive, EngagementSubject::of('day', '2026-11-30'), '2026-11-30 10:00:00');

    expect($shown($this->member))->toBe([$us->key])
        ->and($shown(User::factory()->create(['signup_country' => 'DE', 'created_at' => '2026-12-05 10:00:00'])))->toBe([$new->key])
        ->and($shown(User::factory()->create(['signup_country' => 'CA', 'created_at' => '2026-09-01 10:00:00'])))->toBe([$us->key, $away->key])
        ->and($shown(User::factory()->unverified()->create(['signup_country' => 'US'])))->toBe([])
        ->and($shown(User::factory()->moderator()->create(['signup_country' => 'US'])))->toBe([]);
});

it('joins a member who accepted its rules, due its days from now, once, and only while it takes entries', function () {
    $challenge = liveChallenge();

    expect(fn () => app(JoinChallengeAction::class)->handle($this->member, $challenge, false, CarbonImmutable::now()))
        ->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::RULES));

    $entry = joinChallenge($this->member, $challenge);

    expect($entry)->joined_at->toDateTimeString()->toBe('2026-12-10 12:00:00')->consented_at->not->toBeNull()
        ->due_at->toDateTimeString()->toBe('2026-12-17 12:00:00')
        ->and(fn () => joinChallenge($this->member, $challenge))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::JOINED));

    $paused = liveChallenge(['status' => EngagementChallenge::PAUSED]);
    $over = liveChallenge(['closes_at' => '2026-12-09 00:00:00']);
    $german = liveChallenge(['audience' => ['who' => 'everyone', 'countries' => ['DE']]]);

    expect(fn () => joinChallenge($this->member, $paused))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::CLOSED))
        ->and(fn () => joinChallenge($this->member, $over))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::CLOSED))
        ->and(fn () => joinChallenge($this->member, $german))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::NOT_FOR_THEM));
});

it('keeps out of joining a member of its control group', function () {
    $challenge = liveChallenge(['control' => 50]);
    // Kept out by their id: a member made until one is, whatever ids the database gives.
    $kept = User::factory()->create();

    while (! $challenge->keepsOut($kept->id)) {
        $kept = User::factory()->create();
    }

    expect(fn () => joinChallenge($kept, $challenge))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::NOT_FOR_THEM))
        ->and(challengeEntry($kept, $challenge)->group)->toBe('control');
});

it('takes as many entries as its prizes and its overbooking leave, a seat freed by a member out of time', function () {
    // Two prizes, overbooked by half: three seats.
    $challenge = liveChallenge(['prizes' => 2, 'overbooking' => 50]);
    [$first, $second, $third, $fourth] = User::factory()->count(4)->create()->all();

    joinChallenge($first, $challenge);
    joinChallenge($second, $challenge);
    joinChallenge($third, $challenge);

    expect($challenge->seats())->toBe(3)
        ->and(fn () => joinChallenge($fourth, $challenge))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::FULL));

    // A week and a day on, the first three are out of time: their seats are free.
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    expect(app(SettleChallengesAction::class)->handle(CarbonImmutable::now()))->toBe(['expired' => 3, 'completed' => 0, 'finished' => 0])
        ->and(joinChallenge($fourth, $challenge)->joined_at)->not->toBeNull();
});

it('completes a challenge once its tasks are done in the member’s days in it, its XP on the fact of it, once', function () {
    $challenge = liveChallenge();
    // Votes before joining do not count: the day before, nor earlier the day they join.
    voteFor($this->member, 1, '2026-12-09 10:00:00');
    voteFor($this->member, 5, '2026-12-10 09:00:00');
    joinChallenge($this->member, $challenge);
    voteFor($this->member, 2, '2026-12-10 13:00:00');

    expect(challengeEntry($this->member, $challenge)->completed_at)->toBeNull();

    voteFor($this->member, 3, '2026-12-11 10:00:00');
    voteFor($this->member, 4, '2026-12-11 11:00:00');

    expect(challengeEntry($this->member, $challenge))->completed_at->not->toBeNull()->prize->toBe('none')
        ->and(EngagementFact::query()->where('signal', 'challenge.completed')->sole())->subject->toBe("challenge:{$challenge->id}")->value->toBe(100)
        ->and((int) EngagementXpEntry::query()->where('signal', 'challenge.completed')->sum('xp'))->toBe(100);
});

it('gives the prize to the first members done while one is left, the rest doing it once they ran out, and takes no entries once they all went', function () {
    // One prize, overbooked twice over: three seats.
    $challenge = liveChallenge(['prizes' => 1, 'overbooking' => 200, 'prize' => 'A $5 gift card']);
    [$first, $second, $third] = User::factory()->count(3)->create()->all();
    joinChallenge($first, $challenge);
    joinChallenge($second, $challenge);

    foreach ([$second, $first] as $member) {
        voteFor($member, 1, '2026-12-10 13:00:00');
        voteFor($member, 2, '2026-12-10 13:00:00');
    }

    expect(challengeEntry($second, $challenge)->prize)->toBe('review')
        ->and(challengeEntry($first, $challenge)->prize)->toBe('missed')
        // A seat is left, the prize is not.
        ->and(fn () => joinChallenge($third, $challenge))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::FULL));
});

it('gives a challenge’s medal and streak freezes to everyone who does it', function () {
    // Given by hand alone, so only the challenge gives it here.
    $medal = tap(EngagementMedal::query()->where('key', 'bug-hunter')->sole())->update(['status' => EngagementMedal::ACTIVE]);
    $challenge = liveChallenge(['rewards' => [['type' => 'xp', 'xp' => 50], ['type' => 'medal', 'medal' => $medal->key], ['type' => 'freezes', 'count' => 2]]]);
    joinChallenge($this->member, $challenge);
    voteFor($this->member, 1, '2026-12-10 13:00:00');
    voteFor($this->member, 2, '2026-12-10 13:00:00');

    expect(EngagementMedalAward::query()->where('user_id', $this->member->id)->where('medal_id', $medal->id)->sole()->source)->toBe(EngagementMedalAward::FROM_CHALLENGE)
        ->and(EngagementStreak::query()->find($this->member->id)?->freezes)->toBeGreaterThanOrEqual(2);
});

it('counts nothing once a member is out of time, nor once the challenge is finished; a paused one still counts its members', function () {
    $challenge = liveChallenge();
    $finished = liveChallenge();
    $paused = liveChallenge();
    joinChallenge($this->member, $challenge);
    joinChallenge($this->member, $finished);
    joinChallenge($this->member, $paused);
    $finished->update(['status' => EngagementChallenge::FINISHED]);
    $paused->update(['status' => EngagementChallenge::PAUSED]);

    voteFor($this->member, 1, '2026-12-10 13:00:00');
    voteFor($this->member, 2, '2026-12-10 13:00:00');

    expect(challengeEntry($this->member, $paused)->completed_at)->not->toBeNull()
        ->and(challengeEntry($this->member, $finished)->completed_at)->toBeNull();

    // A week and a day on: the votes come after the member is due.
    $late = liveChallenge();
    $other = User::factory()->create();
    joinChallenge($other, $late);
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    voteFor($other, 1, '2026-12-18 11:00:00');
    voteFor($other, 2, '2026-12-18 11:00:00');

    expect(challengeEntry($other, $late)->completed_at)->toBeNull();

    app(SettleChallengesAction::class)->handle(CarbonImmutable::now());

    expect(challengeEntry($other, $late)->expired_at)->not->toBeNull()
        ->and(challengeEntry($this->member, $finished)->expired_at)->not->toBeNull();
});

it('looks at a member as soon as they write a fact only a challenge’s tasks read, and completes it', function () {
    // Following an author: read by no XP rule, medal, quest nor board here — by this challenge's task alone.
    $challenge = liveChallenge(['tasks' => ['match' => 'all', 'rows' => [taskRow('author.followed', 1, ['type' => 'joined'])]]]);
    joinChallenge($this->member, $challenge);

    engagementFact($this->member, EngagementSignal::AuthorFollowed, EngagementSubject::user(User::factory()->create()->id), '2026-12-10 13:00:00');

    expect(challengeEntry($this->member, $challenge)->completed_at)->not->toBeNull();
});

it('completes, rather than puts out of time, a member who did its tasks in their days but was looked at too late', function () {
    $challenge = liveChallenge();
    joinChallenge($this->member, $challenge);
    // Their votes in their last moments, the look at them waiting on a queue backed up past the half hour.
    Bus::fake([EvaluateEngagementJob::class]);
    voteFor($this->member, 1, '2026-12-17 11:50:00');
    voteFor($this->member, 2, '2026-12-17 11:55:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-17 13:00:00'));

    expect(app(SettleChallengesAction::class)->handle(CarbonImmutable::now()))->toBe(['expired' => 0, 'completed' => 1, 'finished' => 0])
        ->and(challengeEntry($this->member, $challenge))->completed_at->not->toBeNull()->expired_at->toBeNull()
        ->and(EngagementFact::query()->where('signal', 'challenge.completed')->where('user_id', $this->member->id)->exists())->toBeTrue();
});

it('finishes a live challenge past its closing once nobody is left doing its tasks', function () {
    $challenge = liveChallenge(['closes_at' => '2026-12-12 00:00:00']);
    joinChallenge($this->member, $challenge);
    $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00'));

    expect(app(SettleChallengesAction::class)->handle(CarbonImmutable::now())['finished'])->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    expect(app(SettleChallengesAction::class)->handle(CarbonImmutable::now()))->toBe(['expired' => 1, 'completed' => 0, 'finished' => 1])
        ->and($challenge->fresh()->status)->toBe(EngagementChallenge::FINISHED);
});

it('forgets a deleted account’s challenges', function () {
    joinChallenge($this->member, liveChallenge());

    app(ForgetAccountEngagementAction::class)->handle($this->member->id);

    expect(EngagementChallengeEntry::query()->exists())->toBeFalse();
});

it('keeps a member’s days in a challenge to a challenge’s tasks: a quest refuses them', function () {
    $admin = User::factory()->admin()->create();
    $quest = EngagementQuest::query()->where('key', 'try-the-games')->sole();

    expect(fn () => app(SaveEngagementQuestAction::class)->handle($admin, $quest, [
        'name' => $quest->name, 'status' => 'draft', 'kind' => 'personal', 'days' => null, 'starts_on' => null, 'ends_on' => null,
        'audience' => null, 'tasks' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]], 'rewards' => $quest->rewards,
    ]))->toThrow(CannotManageEngagementException::class);
});

it('frees the seat of a member whose prize was refused, so its prize can be won again', function () {
    // One prize, no overbooking: one seat.
    $challenge = liveChallenge(['prizes' => 1]);
    [$first, $second] = User::factory()->count(2)->create()->all();
    joinChallenge($first, $challenge);
    voteFor($first, 1, '2026-12-10 13:00:00');
    voteFor($first, 2, '2026-12-10 13:00:00');

    expect(fn () => joinChallenge($second, $challenge))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::FULL));

    challengeEntry($first, $challenge)->update(['prize' => EngagementChallengeEntry::REJECTED]);

    expect(joinChallenge($second, $challenge)->joined_at)->not->toBeNull();
});

it('keeps the key of a medal a challenge gives, and a medal’s condition from counting days in a challenge', function () {
    $admin = User::factory()->admin()->create();
    $medal = EngagementMedal::query()->where('key', 'bug-hunter')->sole();
    liveChallenge(['rewards' => [['type' => 'medal', 'medal' => 'bug-hunter']]]);
    $data = [
        'name' => $medal->name, 'key' => 'bug-hunter-renamed', 'description' => $medal->description, 'collection' => null,
        'type' => $medal->type, 'repeat' => null, 'xp' => 10, 'hidden' => false, 'from' => null, 'to' => null, 'status' => 'draft',
        'condition' => null, 'tiers' => [],
    ];

    expect(fn () => app(SaveEngagementMedalAction::class)->handle($admin, $medal, $data))->toThrow(ValidationException::class)
        ->and(fn () => app(SaveEngagementMedalAction::class)->handle($admin, $medal, [...$data, 'key' => 'bug-hunter', 'condition' => ['match' => 'all', 'rows' => [taskRow('vote.cast', 1, ['type' => 'joined'])]]]))
        ->toThrow(ValidationException::class);
});

it('refuses to join a member whose address is no longer confirmed, shown it or not', function () {
    $challenge = liveChallenge();
    app(OfferChallengesAction::class)->handle($this->member, CarbonImmutable::now());
    $this->member->forceFill(['email_verified_at' => null])->save();

    expect(fn () => joinChallenge($this->member->fresh(), $challenge))->toThrow(fn (CannotJoinChallengeException $e) => expect($e->reason)->toBe(CannotJoinChallengeException::NOT_FOR_THEM));
});
