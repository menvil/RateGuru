<?php

use App\Actions\Engagement\EvaluateEngagementAction;
use App\Enums\EngagementSignal;
use App\Models\EngagementFact;
use App\Models\EngagementProfile;
use App\Models\EngagementXpEntry;
use App\Models\GameAttempt;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * XP and levels (docs/architecture/engagement.md, "XP and levels"): each fact
 * looked at once and given its signal's XP — nothing past the day's limit,
 * the group's cap, or what is given once — the total kept as one row, and a
 * level reached a fact of its own.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

function xpOf(User $user): int
{
    return (int) EngagementProfile::query()->find($user->id)?->xp;
}

it('gives a vote its XP up to the day limit, and the next day again', function () {
    $member = User::factory()->create();

    foreach (range(1, 32) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }

    engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(100), '2026-12-11 10:00:00');

    expect(xpOf($member))->toBe(31)
        ->and(EngagementXpEntry::query()->where('xp', 0)->count())->toBe(2);
});

it('gives what is given once in an account life once', function () {
    $member = User::factory()->create();

    engagementFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once());
    engagementFact($member, EngagementSignal::AccountEmailConfirmed, EngagementSubject::once());

    expect(xpOf($member))->toBe(50);
});

it('gives a finished game XP for finishing and the score share, a new best, and a quarter for a version played again', function () {
    $member = User::factory()->create();
    $first = GameAttempt::factory()->completed()->create(['user_id' => $member->id, 'completed_at' => '2026-12-10 09:00:00']);
    $again = GameAttempt::factory()->completed()->create(['user_id' => $member->id, 'version_id' => $first->version_id, 'game_id' => $first->game_id, 'completed_at' => '2026-12-10 09:30:00']);
    $game = ['game' => (string) $first->game_id];

    // 10 for finishing, 30 × 70% for the score.
    engagementFact($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', $first->id), '2026-12-10 09:00:00', 70, $game);

    expect(xpOf($member))->toBe(31);

    // Played again, better: (10 + 30 × 90% + 10 for the best) × 25% = 12.
    engagementFact($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', $again->id), '2026-12-10 09:30:00', 90, $game);

    expect(xpOf($member))->toBe(31 + 12);
});

it('caps a day of games and duels together', function () {
    $member = User::factory()->create();

    foreach (range(1, 20) as $duel) {
        engagementFact($member, EngagementSignal::DuelWon, EngagementSubject::of('duel', $duel), filters: ['game' => '1']);
    }

    // Twenty wins of 20 would be 400; the day stops at 300.
    expect(xpOf($member))->toBe(300);
});

it('sets the level the total reaches, and records each level reached', function () {
    $member = User::factory()->create();

    engagementFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once());

    foreach (range(1, 30) as $post) {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post($post));
    }

    foreach (range(1, 3) as $post) {
        engagementFact($member, EngagementSignal::PostPublished, EngagementSubject::post(100 + $post));
    }

    // 25 + 30 + 60 = 115: past Explorer's 100.
    expect(xpOf($member))->toBe(115)
        ->and(EngagementProfile::query()->find($member->id)->level)->toBe(2)
        ->and(EngagementFact::query()->where('signal', 'level.reached')->sole())->subject->toBe('level:2')->value->toBe(2);
});

it('takes back the XP of a fact a decision took back, and keeps the level once reached', function () {
    $member = User::factory()->create();
    engagementFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once());
    foreach (range(1, 4) as $post) {
        engagementFact($member, EngagementSignal::PostPublished, EngagementSubject::post($post), $post === 4 ? '2026-12-11 10:00:00' : '2026-12-10 10:00:00');
    }

    expect(xpOf($member))->toBe(105)
        ->and(EngagementProfile::query()->find($member->id)->level)->toBe(2);

    EngagementFact::query()->where('signal', 'post.published')->where('subject', 'post:4')->delete();
    app(EvaluateEngagementAction::class)->handle($member->id);

    expect(xpOf($member))->toBe(85)
        ->and(EngagementProfile::query()->find($member->id)->level)->toBe(2);
});

it('gives a perfect game played again the same share a replay gets', function () {
    $member = User::factory()->create();
    $first = GameAttempt::factory()->completed()->create(['user_id' => $member->id]);
    $again = GameAttempt::factory()->completed()->create(['user_id' => $member->id, 'version_id' => $first->version_id, 'game_id' => $first->game_id]);
    $game = ['game' => (string) $first->game_id];

    engagementFact($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', $first->id), '2026-12-10 09:00:00', 100, $game);
    engagementFact($member, EngagementSignal::GamePerfect, EngagementSubject::of('attempt', $first->id), '2026-12-10 09:00:00', 100, $game);
    $before = xpOf($member);
    engagementFact($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', $again->id), '2026-12-10 09:30:00', 100, $game);
    engagementFact($member, EngagementSignal::GamePerfect, EngagementSubject::of('attempt', $again->id), '2026-12-10 09:30:00', 100, $game);

    // 10 + 30 = 40 and 15 first; played again, a quarter of each: 10 and 4.
    expect($before)->toBe(55)
        ->and(xpOf($member) - $before)->toBe(14);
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

it('runs again only members with facts worth XP not looked at yet', function () {
    $member = User::factory()->create();
    engagementFact($member, EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', 0), '2026-12-10 10:00:00', null, ['game' => '1', 'outcome' => 'right', 'round_type' => 'objective']);

    $this->artisan('engagement:evaluate')->expectsOutput('Looked at 0 members.')->assertSuccessful();
});

it('looks again at a batch whose settlement failed, its entries gone with it, on the next run', function () {
    $member = User::factory()->create();
    siteLevelStep(2)->update(['threshold' => 1]);
    $fail = true;
    // The level's fact cannot be written once.
    DB::listen(function ($query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'insert') && str_contains($query->sql, 'engagement_facts') && in_array('level.reached', $query->bindings, true)) {
            throw new RuntimeException('The journal is away.');
        }
    });

    try {
        engagementFact($member, EngagementSignal::VoteCast, EngagementSubject::post(1), '2026-12-10 10:00:00');
    } catch (RuntimeException) {
        // The run failed with it.
    }

    expect(EngagementXpEntry::query()->where('user_id', $member->id)->exists())->toBeFalse();

    $fail = false;
    $this->artisan('engagement:evaluate')->expectsOutput('Looked at 1 member.')->assertSuccessful();

    expect(EngagementXpEntry::query()->where('user_id', $member->id)->count())->toBe(1)
        ->and(EngagementProfile::query()->findOrFail($member->id)->level)->toBe(2);
});

it('undoes a batch whose run lost the member to another part way, leaving its facts to the run that holds them now', function () {
    $member = User::factory()->create();

    foreach ([1, 2] as $post) {
        EngagementFact::query()->forceCreate(['owner' => 'u:'.$member->id, 'user_id' => $member->id, 'signal' => 'vote.cast', 'subject' => "post:{$post}", 'occurred_at' => now(), 'local_day' => '2026-12-10', 'created_at' => now()]);
    }

    $other = null;
    // The run's lease runs out once its first entry is written, and another run takes the member.
    DB::listen(function ($query) use ($member, &$other): void {
        if ($other === null && str_contains($query->sql, 'insert') && str_contains($query->sql, 'engagement_xp_entries')) {
            Cache::lock('engagement-evaluate:'.$member->id)->forceRelease();
            $other = Cache::lock('engagement-evaluate:'.$member->id, 120);
            $other->get();
        }
    });

    expect(app(EvaluateEngagementAction::class)->handle($member->id))->toBeTrue()
        ->and(EngagementXpEntry::query()->where('user_id', $member->id)->exists())->toBeFalse()
        ->and(EngagementProfile::query()->find($member->id))->toBeNull();

    $other->release();

    expect(app(EvaluateEngagementAction::class)->handle($member->id))->toBeFalse()
        ->and(EngagementXpEntry::query()->where('user_id', $member->id)->count())->toBe(2)
        ->and(xpOf($member))->toBe(2);
});

it('looks at the other members when one run fails, and says the run failed', function () {
    [$failing, $member] = User::factory()->count(2)->create()->all();

    foreach ([$failing, $member] as $user) {
        EngagementFact::query()->forceCreate(['owner' => 'u:'.$user->id, 'user_id' => $user->id, 'signal' => 'vote.cast', 'subject' => 'post:1', 'occurred_at' => now(), 'local_day' => '2026-12-10', 'created_at' => now()]);
    }

    DB::listen(function ($query) use ($failing): void {
        if (str_contains($query->sql, 'insert') && str_contains($query->sql, 'engagement_xp_entries') && ($query->bindings[0] ?? null) === $failing->id) {
            throw new RuntimeException('The journal is away.');
        }
    });

    $this->artisan('engagement:evaluate')
        ->expectsOutput('Looked at 1 member.')
        ->expectsOutput('Could not look at 1 member; their facts wait for the next run.')
        ->assertFailed();

    expect(xpOf($member))->toBe(1)
        ->and(EngagementXpEntry::query()->where('user_id', $failing->id)->exists())->toBeFalse();
});
