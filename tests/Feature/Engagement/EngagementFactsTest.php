<?php

use App\Actions\Engagement\RecordEngagementFactAction;
use App\Enums\EngagementSignal;
use App\Enums\EngagementSignalGroup;
use App\Enums\EngagementSignalStatus;
use App\Models\EngagementFact;
use App\Models\User;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * The journal Engagement reads (docs/architecture/engagement.md): one fact of
 * a signal for a subject, whoever records it again; a member's dated on their
 * own day; nothing for a Persona or staff; written after what the member did
 * commits, never for something rolled back, and never in their way.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

function recordFact(User $user, EngagementSignal $signal, EngagementSubject $subject, string $at = '2026-12-10 10:00:00', ?int $value = null, array $filters = []): bool
{
    return app(RecordEngagementFactAction::class)->forMember($user, $signal, $subject, CarbonImmutable::parse($at), $value, $filters);
}

it('records a member fact once, however often the same thing is recorded again', function () {
    $member = User::factory()->create();

    expect(recordFact($member, EngagementSignal::VoteCast, EngagementSubject::post(12), filters: ['category' => 'Showcase']))->toBeTrue()
        // The vote taken back and cast again an hour later: still the one fact, with its first moment.
        ->and(recordFact($member, EngagementSignal::VoteCast, EngagementSubject::post(12), '2026-12-10 11:00:00'))->toBeFalse()
        ->and(recordFact($member, EngagementSignal::VoteCast, EngagementSubject::post(13)))->toBeTrue();

    $fact = EngagementFact::query()->where('subject', 'post:12')->sole();

    expect(EngagementFact::query()->count())->toBe(2)
        ->and($fact->owner)->toBe('u:'.$member->id)
        ->and($fact->user_id)->toBe($member->id)
        ->and($fact->signal)->toBe(EngagementSignal::VoteCast)
        ->and($fact->occurred_at->toDateTimeString())->toBe('2026-12-10 10:00:00')
        ->and($fact->local_day)->toBe('2026-12-10')
        ->and($fact->filters)->toBe(['category' => 'Showcase'])
        ->and($fact->value)->toBeNull();
});

it('keeps one fact a person has once, and the value a fact carries', function () {
    $member = User::factory()->create();

    recordFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once());
    recordFact($member, EngagementSignal::AccountRegistered, EngagementSubject::once(), '2026-12-11 09:00:00');
    recordFact($member, EngagementSignal::GamePoints, EngagementSubject::of('attempt', 7), value: 840, filters: ['game' => 'eagle-eye']);

    expect(EngagementFact::query()->where('signal', 'account.registered')->sole()->subject)->toBe('')
        ->and(EngagementFact::query()->where('signal', 'game.points')->sole()->value)->toBe(840);
});

it('dates a member fact on their own day, not the UTC one', function () {
    $berlin = User::factory()->create();
    $berlin->forceFill(['timezone' => 'Europe/Berlin'])->save();
    $newYork = User::factory()->create();
    $newYork->forceFill(['timezone' => 'America/New_York'])->save();

    // Half past eleven at night in UTC: already tomorrow in Berlin, still the evening before in New York.
    recordFact($berlin, EngagementSignal::VoteCast, EngagementSubject::post(1), '2026-12-10 23:30:00');
    recordFact($newYork, EngagementSignal::VoteCast, EngagementSubject::post(1), '2026-12-11 03:30:00');

    expect(EngagementFact::query()->where('user_id', $berlin->id)->sole()->local_day)->toBe('2026-12-11')
        ->and(EngagementFact::query()->where('user_id', $newYork->id)->sole()->local_day)->toBe('2026-12-10');
});

it('records nothing for a Persona or a member of staff', function (Closure $make) {
    $user = $make();

    expect(recordFact($user, EngagementSignal::VoteCast, EngagementSubject::post(12)))->toBeFalse()
        ->and(EngagementFact::query()->exists())->toBeFalse();
})->with([
    'a Persona' => [fn () => User::factory()->persona()->create()],
    'an administrator' => [fn () => User::factory()->admin()->create()],
    'a moderator' => [fn () => User::factory()->moderator()->create()],
]);

it('writes the fact once what the member did commits, and none for something rolled back', function () {
    $member = User::factory()->create();
    $facts = app(RecordEngagementFactAction::class);

    try {
        DB::transaction(function () use ($facts, $member): void {
            $facts->record($member, EngagementSignal::VoteCast, EngagementSubject::post(1), CarbonImmutable::now());

            throw new RuntimeException('The vote failed.');
        });
    } catch (RuntimeException) {
        // The vote's own failure.
    }

    DB::transaction(function () use ($facts, $member): void {
        $facts->record($member, EngagementSignal::VoteCast, EngagementSubject::post(2), CarbonImmutable::now());

        // Not yet: the vote is not in until its transaction commits.
        expect(EngagementFact::query()->exists())->toBeFalse();
    });

    expect(EngagementFact::query()->pluck('subject')->all())->toBe(['post:2']);
});

it('reports a fact it cannot write, never in the member way', function () {
    Exceptions::fake();
    $member = User::factory()->create();

    // A detail the signal does not carry is a programming error.
    app(RecordEngagementFactAction::class)->record($member, EngagementSignal::VoteCast, EngagementSubject::post(1), CarbonImmutable::now(), filters: ['game' => 'eagle-eye']);

    expect(EngagementFact::query()->exists())->toBeFalse();
    Exceptions::assertReported(fn (InvalidArgumentException $exception): bool => str_contains($exception->getMessage(), 'carries no [game]'));
});

it('refuses a detail a signal does not carry, and an empty or overlong one', function (array $filters) {
    recordFact(User::factory()->create(), EngagementSignal::RoundAnswered, EngagementSubject::of('attempt', 1, 'round', 1), filters: $filters);
})->with([
    'not carried' => [['category' => 'Showcase']],
    'empty' => [['game' => '']],
    'too long' => [['game' => str_repeat('g', 65)]],
])->throws(InvalidArgumentException::class);

it('keeps a subject to short words and numbers in pairs', function (array $parts) {
    EngagementSubject::of(...$parts);
})->with([
    'odd' => [['post']],
    'spaces' => [['post', '1 2']],
    'colon' => [['post', 'a:b']],
    'upper case' => [['Post', 1]],
])->throws(InvalidArgumentException::class);

it('lists every signal with a group, a label, a description, a way to count it, and keys in group.thing form', function () {
    foreach (EngagementSignal::cases() as $signal) {
        expect($signal->value)->toMatch('/\A[a-z_]+\.[a-z_]+\z/')
            ->and($signal->label())->not->toBe('')
            ->and($signal->description())->toEndWith('.')
            ->and($signal->counts())->not->toBeEmpty()
            ->and(array_unique(array_map(fn ($count) => $count->value, $signal->counts())))->toHaveCount(count($signal->counts()));
    }

    expect(collect(EngagementSignal::cases())->map->group()->unique()->count())->toBe(count(EngagementSignalGroup::cases()));
});

it('lets a guest have only game and duel facts, and lists referrals and friend duels as not recorded by the site', function () {
    $guests = collect(EngagementSignal::cases())->filter->guestsToo()->map->group()->unique()->values()->all();

    expect($guests)->toEqualCanonicalizing([EngagementSignalGroup::Games, EngagementSignalGroup::Duels])
        ->and(EngagementSignal::InviteRegistered->status())->toBe(EngagementSignalStatus::WithReferrals)
        ->and(EngagementSignal::DuelSent->status())->toBe(EngagementSignalStatus::WithFriendDuels)
        ->and(EngagementSignal::VoteCast->status())->toBe(EngagementSignalStatus::Recorded)
        // Every signal the site's own actions give is recorded now.
        ->and(collect(EngagementSignal::cases())->filter(fn (EngagementSignal $signal): bool => $signal->status() === EngagementSignalStatus::NotYetRecorded)->all())->toBe([]);
});
