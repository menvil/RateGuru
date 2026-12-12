<?php

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementCollection;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\EngagementXpGroup;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;

/*
 * Medals (docs/architecture/engagement.md, "Medals"): given when a member's
 * facts meet a medal's condition — once, tier by tier, or again each week —
 * each award a fact carrying the medal's XP; given from history when a medal
 * is switched on; given and taken back by hand, with a reason.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
    $this->member = User::factory()->create();
});

/** A medal of the given type, reading votes cast. */
function voterMedal(array $attributes = [], array $tiers = []): EngagementMedal
{
    $medal = EngagementMedal::query()->create([
        'key' => 'test-voter',
        'name' => 'Test Voter',
        'type' => EngagementMedal::ONCE,
        'status' => EngagementMedal::ACTIVE,
        'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 2, 'period' => ['type' => 'all']]]],
        'xp' => 10,
        ...$attributes,
    ]);

    foreach ($tiers as $position => $threshold) {
        $medal->tiers()->create(['position' => $position + 1, 'threshold' => $threshold]);
    }

    return $medal->fresh();
}

function votes(User $member, int $count, int $from = 1): void
{
    foreach (range($from, $from + $count - 1) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }
}

it('gives a medal once its condition is met, as a fact carrying its XP and collection', function () {
    voterMedal(['collection_id' => EngagementCollection::query()->where('key', 'activity')->value('id')]);

    votes($this->member, 1);
    expect(EngagementMedalAward::query()->exists())->toBeFalse();

    votes($this->member, 2, 2);

    $fact = EngagementFact::query()->where('signal', 'medal.earned')->sole();

    expect(EngagementMedalAward::query()->sole())->source->toBe('rule')->tier->toBe(0)
        ->and($fact->subject)->toBe('medal:test-voter')
        ->and($fact->filters)->toBe(['collection' => 'activity'])
        // 3 votes and the medal's 10.
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(13);
});

it('starts with the brief medals as drafts, in its five collections, each one the engine can give', function () {
    $medals = EngagementMedal::query()->get();

    expect(EngagementCollection::query()->orderBy('position')->pluck('key')->all())->toBe(['welcome', 'loyalty', 'activity', 'expertise', 'special'])
        ->and($medals)->toHaveCount(27)
        ->and($medals->pluck('status')->unique()->all())->toBe([EngagementMedal::DRAFT])
        ->and(EngagementMedal::query()->where('key', 'voter')->sole()->tiers()->pluck('threshold')->all())->toBe([10, 50, 250, 1000, 5000])
        ->and(EngagementMedal::query()->where('key', 'bug-hunter')->sole()->byHand())->toBeTrue();

    $medals->each(fn (EngagementMedal $medal) => $medal->ensureValid());
});

it('never gives a medal given by hand only by a condition, nor from history', function () {
    $medal = voterMedal(['condition' => null]);
    votes($this->member, 3);

    app(ManageMedalsAction::class)->activate(User::factory()->admin()->create(), $medal);

    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(app(ManageMedalsAction::class)->give(User::factory()->admin()->create(), $this->member, $medal, 0, 'Found a bug.'))->toBeTrue();
});

it('gives tiers one by one, each at its own threshold', function () {
    voterMedal(['type' => EngagementMedal::TIERS], [2, 4, 8]);

    votes($this->member, 5);

    expect(EngagementMedalAward::query()->orderBy('tier')->pluck('tier')->all())->toBe([1, 2]);
});

it('gives a repeated medal again in each week of the member own', function () {
    voterMedal(['type' => EngagementMedal::REPEAT, 'repeat' => 'week', 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1, 'period' => ['type' => 'week']]]]]);

    votes($this->member, 1);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
    engagementFact($this->member, EngagementSignal::VoteCast, EngagementSubject::post(99), '2026-12-15 10:00:00');

    expect(EngagementMedalAward::query()->orderBy('period')->pluck('period')->all())->toBe(['2026-w50', '2026-w51']);
});

it('gives nothing outside a medal window, for a draft, or to a Persona', function () {
    voterMedal(['available_to' => '2026-12-01 00:00:00']);
    $draft = voterMedal(['key' => 'draft-voter', 'status' => EngagementMedal::DRAFT]);
    $persona = User::factory()->persona()->create();

    votes($this->member, 3);

    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(app(AwardMedalsAction::class)->handle($persona, CarbonImmutable::now()))->toBe(0)
        ->and($draft->status)->toBe('draft');
});

it('gives a medal switched on to the members whose history earns it, quietly', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal(['status' => EngagementMedal::DRAFT]);
    votes($this->member, 3);

    app(ManageMedalsAction::class)->activate($admin, $medal);

    expect(EngagementMedalAward::query()->sole())->source->toBe('history')->notified_at->toBeNull();
});

it('gives a medal by hand with why, and takes one back with why, its XP going with it', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal(['condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 1000, 'period' => ['type' => 'all']]]]]);
    $manage = app(ManageMedalsAction::class);

    expect($manage->give($admin, $this->member, $medal, 0, 'For the photo contest.'))->toBeTrue()
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(10);

    $award = EngagementMedalAward::query()->sole();

    expect($award)->source->toBe('manual')->awarded_by_user_id->toBe($admin->id)->reason->toBe('For the photo contest.');

    $manage->revoke($admin, $award, 'Given by mistake.');

    expect($award->fresh())->revoked_at->not->toBeNull()->revoke_reason->toBe('Given by mistake.')->revoked_by_user_id->toBe($admin->id)
        ->and(EngagementFact::query()->where('signal', 'medal.earned')->exists())->toBeFalse()
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(0);

    // Taken back by hand, never given again by its condition.
    expect(app(AwardMedalsAction::class)->handle($this->member, CarbonImmutable::now()))->toBe(0);
});

it('refuses a reason too short, and anyone but an active administrator', function () {
    $admin = User::factory()->admin()->create();
    $medal = voterMedal();
    $manage = app(ManageMedalsAction::class);

    expect(fn () => $manage->give($admin, $this->member, $medal, 0, 'no'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manage->give($admin, User::factory()->moderator()->create(), $medal, 0, 'For the contest.'))->toThrow(CannotManageEngagementException::class)
        ->and(EngagementMedalAward::query()->exists())->toBeFalse();

    $manage->give($admin, $this->member, $medal, 0, 'For the contest.');
    $award = EngagementMedalAward::query()->sole();

    expect(fn () => $manage->revoke($admin, $award, 'no'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manage->revoke(User::factory()->moderator()->create(), $award, 'Not yours to take.'))->toThrow(CannotManageEngagementException::class);
});

it('gives a repeated medal by hand in the member own week', function () {
    // Sunday 22:00 in UTC is Monday 01:00 in Moscow: the member's week 51.
    $this->travelTo(CarbonImmutable::parse('2026-12-13 22:00:00'));
    $this->member->forceFill(['timezone' => 'Europe/Moscow'])->save();
    $medal = voterMedal(['type' => EngagementMedal::REPEAT, 'repeat' => 'week']);

    app(ManageMedalsAction::class)->give(User::factory()->admin()->create(), $this->member, $medal, 0, 'Weekly pick.');

    expect(EngagementMedalAward::query()->sole()->period)->toBe('2026-w51');
});

it('refuses a medal the engine cannot give, and still gives the others when one cannot be read', function (array $attributes) {
    expect(fn () => voterMedal(['key' => 'broken', ...$attributes]))->toThrow(InvalidArgumentException::class);
})->with([
    'a key a fact cannot name' => [['key' => 'First.Vote']],
    'a repeated medal with no period' => [['type' => EngagementMedal::REPEAT]],
    'a period for a medal given once' => [['repeat' => 'week']],
    'tiers of any one row' => [['type' => EngagementMedal::TIERS, 'condition' => ['match' => 'any', 'rows' => [['signal' => 'vote.cast', 'count' => 'count', 'op' => 'gte', 'value' => 2]]]]],
    'tiers given by hand' => [['type' => EngagementMedal::TIERS, 'condition' => null]],
    'tiers of whether there is one' => [['type' => EngagementMedal::TIERS, 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1]]]]],
    'a condition it cannot read' => [['condition' => ['rows' => [['signal' => 'vote.cast', 'count' => 'sum', 'op' => 'gte', 'value' => 2]]]]],
]);

it('looks at the member other medals past one that cannot be read', function () {
    voterMedal(['key' => 'first-voter', 'condition' => ['match' => 'all', 'rows' => [['signal' => 'vote.cast', 'count' => 'first', 'op' => 'gte', 'value' => 1]]]]);
    $broken = voterMedal(['key' => 'broken']);
    // Written past the model's own check, as an older or hand-edited row would be.
    EngagementMedal::query()->whereKey($broken->id)->update(['condition' => json_encode(['rows' => [['signal' => 'vote.cast', 'count' => 'sum', 'op' => 'gte', 'value' => 2]]])]);

    votes($this->member, 1);

    expect(EngagementMedalAward::query()->sole()->medal_id)->not->toBe($broken->id);
});

it('keeps medal XP whole and the day of actions untouched, whatever their cap', function () {
    EngagementXpGroup::query()->where('key', EngagementXpGroup::ACTIONS)->update(['daily_cap' => 2]);
    voterMedal(['xp' => 500]);

    votes($this->member, 3);

    // 2 for the votes, the day's actions capped there, and the medal's 500 whole.
    expect(EngagementProfile::query()->find($this->member->id)->xp)->toBe(502);
});

it('forgets the medals of an account taken back by the owner of its address', function () {
    voterMedal();
    votes($this->member, 2);

    app(ForgetAccountEngagementAction::class)->handle($this->member->id);

    expect(EngagementMedalAward::query()->exists())->toBeFalse()
        ->and(EngagementProfile::query()->find($this->member->id))->toBeNull();
});
