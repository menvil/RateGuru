<?php

use App\Actions\Engagement\AwardMedalsAction;
use App\Actions\Engagement\ManageMedalsAction;
use App\Enums\EngagementSignal;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementCollection;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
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
        'key' => 'voter',
        'name' => 'The Voter',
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
    $collection = EngagementCollection::query()->create(['key' => 'activity', 'name' => 'Activity']);
    voterMedal(['collection_id' => $collection->id]);

    votes($this->member, 1);
    expect(EngagementMedalAward::query()->exists())->toBeFalse();

    votes($this->member, 2, 2);

    $fact = EngagementFact::query()->where('signal', 'medal.earned')->sole();

    expect(EngagementMedalAward::query()->sole())->source->toBe('rule')->tier->toBe(0)
        ->and($fact->subject)->toBe('medal:voter')
        ->and($fact->filters)->toBe(['collection' => 'activity'])
        // 3 votes and the medal's 10.
        ->and(EngagementProfile::query()->find($this->member->id)->xp)->toBe(13);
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
    app(ManageMedalsAction::class)->give($admin, $this->member, $medal, 0, '');
    $award = EngagementMedalAward::query()->sole();

    expect(fn () => app(ManageMedalsAction::class)->revoke($admin, $award, 'no'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ManageMedalsAction::class)->revoke(User::factory()->moderator()->create(), $award, 'Not yours to take.'))->toThrow(CannotManageEngagementException::class);
});
