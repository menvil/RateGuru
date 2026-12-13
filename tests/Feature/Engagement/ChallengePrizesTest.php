<?php

use App\Actions\Engagement\AddChallengeCodesAction;
use App\Actions\Engagement\DecideChallengePrizeAction;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Filament\Pages\EngagementPrizesPage;
use App\Models\AccountBrowser;
use App\Models\EngagementChallengeCode;
use App\Models\EngagementChallengeEntry;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Notifications\ChallengePrizeGivenNotification;
use App\Notifications\ChallengePrizeRefusedNotification;
use App\Queries\Engagement\ChallengeRiskQuery;
use App\Support\Engagement\SiteChallenges;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * A challenge's prizes given out (docs/admin/engagement.md, "Challenges"): its
 * codes loaded ahead, each prize waiting given with the next one or a typed
 * one — once, told in the bell and by email, shown on the journey — or
 * refused with a reason, its prize back in the challenge; and what an
 * administrator weighs before giving one.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    allowEngagementOnSite();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    $this->admin = User::factory()->admin()->create();
    $this->challenge = liveChallenge(['prize' => 'A $5 gift card', 'prizes' => 2, 'rules' => 'One a person.']);
});

/** A member who joined the challenge at 12:00 and did it at the time given, their prize waiting for a check. */
function prizeWaiting(mixed $challenge, string $done = '2026-12-10 13:00:00', array $member = []): EngagementChallengeEntry
{
    $user = User::factory()->create($member);

    return EngagementChallengeEntry::query()->create([
        'challenge_id' => $challenge->id, 'user_id' => $user->id, 'group' => 'shown', 'seen_at' => now(), 'joined_at' => now(),
        'consented_at' => now(), 'due_at' => now()->addDays(7), 'completed_at' => $done, 'prize' => EngagementChallengeEntry::IN_REVIEW,
    ]);
}

it('loads codes, one a line, gives each once — the oldest first, or one typed — and tells the member by email with it', function () {
    Notification::fake();
    $added = app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, "CODE-ONE\n\n  CODE-TWO  \nCODE-ONE\n");
    $first = prizeWaiting($this->challenge);
    $second = prizeWaiting($this->challenge);

    expect($added)->toBe(2)
        // Loaded again, or typed as given: passed over, refused — no code goes out twice.
        ->and(app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, "CODE-ONE\nCODE-TWO"))->toBe(0)
        ->and(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $first, 'CODE-TWO'))->toThrow(CannotManageEngagementException::class);

    app(DecideChallengePrizeAction::class)->give($this->admin, $first);
    app(DecideChallengePrizeAction::class)->give($this->admin, $second, 'TYPED-CODE');

    expect($first->fresh()->code->code)->toBe('CODE-ONE')
        ->and($first->fresh())->prize->toBe('approved')->decided_by_user_id->toBe($this->admin->id)
        ->and($second->fresh()->code->code)->toBe('TYPED-CODE')
        // Kept encrypted: the database never holds the code as it is read.
        ->and(EngagementChallengeCode::query()->toBase()->where('id', $first->fresh()->code->id)->value('code'))->not->toContain('CODE-ONE')
        ->and(EngagementChallengeCode::query()->whereNull('given_at')->pluck('id')->count())->toBe(1);

    Notification::assertSentTo($first->user, ChallengePrizeGivenNotification::class, function (ChallengePrizeGivenNotification $notice, array $channels) use ($first): bool {
        $mail = $notice->toMail($first->user);

        // The code as written, escaped rather than read as Markdown.
        return $channels === ['database', 'mail'] && collect($mail->introLines)->contains(fn (mixed $line): bool => str_contains((string) $line, 'CODE-ONE'));
    });

    // Given once: a second decision is refused.
    expect(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $first))->toThrow(CannotManageEngagementException::class);
});

it('refuses to give a prize with no code left and none typed, and refuses one with a reason, its prize back in the challenge', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);

    expect(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $entry))->toThrow(CannotManageEngagementException::class)
        ->and(fn () => app(DecideChallengePrizeAction::class)->refuse($this->admin, $entry, 'No'))->toThrow(CannotManageEngagementException::class);

    app(DecideChallengePrizeAction::class)->refuse($this->admin, $entry, 'Three accounts on one device.');

    expect($entry->fresh())->prize->toBe('rejected')->decision_reason->toBe('Three accounts on one device.');
    Notification::assertSentTo($entry->user, ChallengePrizeRefusedNotification::class);
});

it('says what to weigh: a browser shared with other accounts, a VPN network, another country, and done fast', function () {
    $entry = prizeWaiting($this->challenge, '2026-12-10 12:10:00', ['signup_country' => 'US']);
    $other = User::factory()->create();
    AccountBrowser::query()->create(['user_id' => $entry->user_id, 'visitor_hash' => hash('sha256', 'shared-browser'), 'linked_at' => now()]);
    AccountBrowser::query()->create(['user_id' => $other->id, 'visitor_hash' => hash('sha256', 'shared-browser'), 'linked_at' => now()]);
    analyticsVisit('shared-browser', ['network_day' => '2026-12-10', 'arrived_at' => '2026-12-10 12:05:00', 'country' => 'CA', 'quality_flags' => 32]);

    expect(app(ChallengeRiskQuery::class)->of($entry, CarbonImmutable::now()))->toBe(['level' => 'high', 'factors' => [
        'The same browser as 1 other account',
        'Visits from a hosting, cloud or VPN network',
        'Signed up in US, visits from CA',
        'Done 10 minutes after joining',
    ]]);

    expect(app(ChallengeRiskQuery::class)->of(prizeWaiting($this->challenge), CarbonImmutable::now()))->toBe(['level' => 'low', 'factors' => []]);
});

it('shows the member their code on their journey once it is given', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'MY-CODE');

    expect(app(SiteChallenges::class)->for($entry->user, CarbonImmutable::now())[0])->toMatchArray(['state' => 'done', 'prizeState' => 'approved', 'code' => 'MY-CODE']);
});

it('gives and refuses prizes from Engagement → Prizes, and keeps the log', function () {
    Notification::fake();
    app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, 'CODE-ONE');
    $given = prizeWaiting($this->challenge);
    $refused = prizeWaiting($this->challenge);
    $this->actingAs($this->admin);

    Livewire::test(EngagementPrizesPage::class)
        ->assertSee($given->user->username)
        ->call('decide', $given->id, 'give')->call('confirmDecision')->assertHasNoErrors()
        ->call('decide', $refused->id, 'refuse')->set('reason', 'Shared device.')->call('confirmDecision')->assertHasNoErrors();

    expect($given->fresh()->prize)->toBe('approved')->and($refused->fresh()->prize)->toBe('rejected');

    Livewire::test(EngagementPrizesPage::class, ['tab' => 'rejected'])->assertSee('Shared device.');
});

it('passes a refused prize to the first member who did it once the prizes had run out', function () {
    Notification::fake();
    $refused = prizeWaiting($this->challenge, '2026-12-10 13:00:00');
    $later = prizeWaiting($this->challenge, '2026-12-10 15:00:00');
    $later->update(['prize' => EngagementChallengeEntry::MISSED]);
    $earlier = prizeWaiting($this->challenge, '2026-12-10 14:00:00');
    $earlier->update(['prize' => EngagementChallengeEntry::MISSED]);

    app(DecideChallengePrizeAction::class)->refuse($this->admin, $refused, 'Three accounts on one device.');

    expect($earlier->fresh()->prize)->toBe('review')->and($later->fresh()->prize)->toBe('missed');
});

it('emails a prize given while Engagement is off, and leaves the bell quiet', function () {
    Notification::fake();
    allowEngagementOnSite(false);
    $entry = prizeWaiting($this->challenge);

    app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'OFF-CODE');

    Notification::assertSentTo($entry->user, ChallengePrizeGivenNotification::class, fn ($notice, array $channels): bool => $channels === ['mail']);
});
