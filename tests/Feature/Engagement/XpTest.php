<?php

use App\Actions\Engagement\EvaluateEngagementAction;
use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Models\EngagementFact;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use App\Models\GameAttempt;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;

/*
 * XP and levels (docs/architecture/engagement.md, "XP and levels"): each fact
 * looked at once and given its signal's XP — nothing past the day's limit,
 * the group's cap, or what is given once — the total kept as one row, and a
 * level reached a fact of its own.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

function giveFact(User $user, EngagementSignal $signal, EngagementSubject $subject, string $at = '2026-12-10 10:00:00', ?int $value = null, array $filters = []): void
{
    app(RecordEngagementFactAction::class)->forMember($user, $signal, $subject, CarbonImmutable::parse($at), $value, $filters);
}

function xpOf(User $user): int
{
    return (int) EngagementProfile::query()->find($user->id)?->xp;
}

it('gives a vote its XP up to the day limit, and the next day again', function () {
    $member = User::factory()->create();

    foreach (range(1, 32) as $post) {
        giveFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }

    giveFact($member, EngagementSignal::VoteCast, EngagementSubject::post(100), '2026-12-11 10:00:00');

    expect(xpOf($member))->toBe(31)
        ->and(EngagementXpEntry::query()->where('xp', 0)->count())->toBe(2);
});

it('gives what is given once in an account life once', function () {
    $member = User::factory()->create();

    giveFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once());
    giveFact($member, EngagementSignal::AccountEmailConfirmed, EngagementSubject::once());

    expect(xpOf($member))->toBe(50);
});

it('gives a finished game XP for finishing and the score share, a new best, and a quarter for a version played again', function () {
    $member = User::factory()->create();
    $first = GameAttempt::factory()->completed()->create(['user_id' => $member->id, 'completed_at' => '2026-12-10 09:00:00']);
    $again = GameAttempt::factory()->completed()->create(['user_id' => $member->id, 'version_id' => $first->version_id, 'game_id' => $first->game_id, 'completed_at' => '2026-12-10 09:30:00']);
    $game = ['game' => (string) $first->game_id];

    // 10 for finishing, 30 × 70% for the score.
    giveFact($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', $first->id), '2026-12-10 09:00:00', 70, $game);

    expect(xpOf($member))->toBe(31);

    // Played again, better: (10 + 30 × 90% + 10 for the best) × 25% = 12.
    giveFact($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', $again->id), '2026-12-10 09:30:00', 90, $game);

    expect(xpOf($member))->toBe(31 + 12);
});

it('caps a day of games and duels together', function () {
    $member = User::factory()->create();

    foreach (range(1, 20) as $duel) {
        giveFact($member, EngagementSignal::DuelWon, EngagementSubject::of('duel', $duel), filters: ['game' => '1']);
    }

    // Twenty wins of 20 would be 400; the day stops at 300.
    expect(xpOf($member))->toBe(300);
});

it('sets the level the total reaches, and records each level reached', function () {
    $member = User::factory()->create();

    giveFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once());

    foreach (range(1, 30) as $post) {
        giveFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }

    foreach (range(1, 3) as $post) {
        giveFact($member, EngagementSignal::PostPublished, EngagementSubject::post(100 + $post));
    }

    // 25 + 30 + 60 = 115: past Explorer's 100.
    expect(xpOf($member))->toBe(115)
        ->and(EngagementProfile::query()->find($member->id)->level)->toBe(2)
        ->and(EngagementFact::query()->where('signal', 'level.reached')->sole())->subject->toBe('level:2')->value->toBe(2);
});

it('takes back the XP of a fact a decision took back', function () {
    $member = User::factory()->create();
    giveFact($member, EngagementSignal::PostPublished, EngagementSubject::post(1));

    EngagementFact::query()->where('signal', 'post.published')->delete();
    app(EvaluateEngagementAction::class)->handle($member->id);

    expect(xpOf($member))->toBe(0);
});

it('gives no XP to a Persona or staff, nor keeps a profile for them', function () {
    $persona = User::factory()->persona()->create();
    $fact = EngagementFact::query()->forceCreate(['owner' => 'u:'.$persona->id, 'user_id' => $persona->id, 'signal' => 'vote.cast', 'subject' => 'post:1', 'occurred_at' => now(), 'local_day' => '2026-12-10', 'created_at' => now()]);

    app(EvaluateEngagementAction::class)->handle($persona->id);

    expect(EngagementProfile::query()->find($persona->id))->toBeNull()
        ->and(EngagementXpEntry::query()->where('fact_id', $fact->id)->exists())->toBeFalse();
});

it('looks at the history brought in for every member, once', function () {
    $member = User::factory()->create();
    EngagementFact::query()->forceCreate(['owner' => 'u:'.$member->id, 'user_id' => $member->id, 'signal' => 'vote.cast', 'subject' => 'post:1', 'occurred_at' => now(), 'local_day' => '2026-12-10', 'created_at' => now()]);

    $this->artisan('engagement:evaluate')->expectsOutput('Looked at 1 member.')->assertSuccessful();
    $this->artisan('engagement:evaluate')->expectsOutput('Looked at 0 members.')->assertSuccessful();

    expect(xpOf($member))->toBe(1);
});
