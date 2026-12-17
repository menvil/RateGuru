<?php

use App\Actions\Engagement\AddChallengeCodesAction;
use App\Actions\Engagement\DecideChallengePrizeAction;
use App\Actions\Engagement\ForgetAccountEngagementAction;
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
use App\Support\Traffic\Capture\BotSignals;
use App\Support\Traffic\Capture\PresenceChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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

it('refuses a member, and an administrator demoted meanwhile, at the prize actions themselves, changing nothing', function () {
    Notification::fake();
    $member = User::factory()->create();
    $stale = User::factory()->admin()->create();
    // Demoted after the screen read them: the copy in hand still says administrator.
    User::query()->whereKey($stale->id)->update(['role' => 'moderator']);
    app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, 'CODE-ONE');
    $entry = prizeWaiting($this->challenge);
    $prizes = app(DecideChallengePrizeAction::class);

    foreach ([$member, $stale] as $actor) {
        expect(refusedEngagementChangeAsNotAllowed(fn () => app(AddChallengeCodesAction::class)->handle($actor, $this->challenge, 'CODE-TWO')))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $prizes->give($actor, $entry)))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $prizes->give($actor, $entry, 'TYPED-CODE')))->toBeTrue()
            ->and(refusedEngagementChangeAsNotAllowed(fn () => $prizes->refuse($actor, $entry, 'Three accounts on one device.')))->toBeTrue();
    }

    expect($entry->fresh()->prize)->toBe(EngagementChallengeEntry::IN_REVIEW)
        ->and(EngagementChallengeCode::query()->where('challenge_id', $this->challenge->id)->count())->toBe(1)
        ->and(EngagementChallengeCode::query()->whereNotNull('given_at')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('holds the challenge as its codes are loaded, as giving a prize does', function () {
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, 'CODE-ONE');

    $held = collect($statements)->search(fn (string $sql): bool => preg_match('/from\s+[`"]?engagement_challenges[`"]?\s/', $sql) === 1
        && (DB::getDriverName() === 'sqlite' || str_contains($sql, 'for update')));
    $written = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'insert') && str_contains($sql, 'engagement_challenge_codes'));

    expect($held)->not->toBeFalse()->and($written)->not->toBeFalse()->and($held)->toBeLessThan($written);
});

it('loads a code that holds a letter whose bytes include a line break’s, as one code', function () {
    // "Å" is C3 85 in UTF-8: 85 alone is a line break where the text is read byte by byte.
    expect(app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, "CODE-Å-1\nCODE-2"))->toBe(2)
        ->and(EngagementChallengeCode::query()->count())->toBe(2);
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
    analyticsVisit('shared-browser', ['network_day' => '2026-12-10', 'arrived_at' => '2026-12-10 12:05:00', 'country' => 'CA', 'bot_flags' => BotSignals::DATACENTER]);

    expect(app(ChallengeRiskQuery::class)->of($entry, CarbonImmutable::now()))->toBe(['level' => 'high', 'factors' => [
        'The same browser as 1 other account',
        'Visits from a hosting, cloud or VPN network',
        'Signed up in US, visits from CA',
        'Done 10 minutes after joining',
    ]]);

    expect(app(ChallengeRiskQuery::class)->of(prizeWaiting($this->challenge), CarbonImmutable::now()))->toBe(['level' => 'low', 'factors' => []]);

    // A presence check failed is not the network it came from.
    $screen = prizeWaiting($this->challenge, '2026-12-10 18:00:00');
    AccountBrowser::query()->create(['user_id' => $screen->user_id, 'visitor_hash' => hash('sha256', 'odd-screen'), 'linked_at' => now()]);
    analyticsVisit('odd-screen', ['network_day' => '2026-12-10', 'arrived_at' => '2026-12-10 12:05:00', 'quality_flags' => PresenceChecks::SCREEN]);

    expect(app(ChallengeRiskQuery::class)->of($screen, CarbonImmutable::now())['factors'])->not->toContain('Visits from a hosting, cloud or VPN network');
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
    // The code is all it carries: no way to a journey that does not open while Engagement is off.
    $notice = new ChallengePrizeGivenNotification((int) $this->challenge->id, (int) $entry->id);

    expect($notice->toMail($entry->user)->actionUrl)->toBeNull();

    allowEngagementOnSite();

    expect($notice->toMail($entry->user->fresh())->actionUrl)->toBe(route('account.journey'));
});

it('shows on the journey a prize given or waiting long after the challenge was done, its code with it', function () {
    Notification::fake();
    $given = prizeWaiting($this->challenge, '2026-11-01 13:00:00');
    $waiting = prizeWaiting($this->challenge, '2026-11-01 13:00:00');
    // The challenge no longer taking entries, done six weeks ago: only its prizes keep it on the journey.
    $this->challenge->update(['status' => 'finished']);
    app(DecideChallengePrizeAction::class)->give($this->admin, $given, 'LATE-CODE');

    expect(app(SiteChallenges::class)->for($given->user, CarbonImmutable::now()))->toHaveCount(1)
        ->and(app(SiteChallenges::class)->for($given->user, CarbonImmutable::now())[0])->toMatchArray(['prizeState' => 'approved', 'code' => 'LATE-CODE'])
        ->and(app(SiteChallenges::class)->for($waiting->user, CarbonImmutable::now())[0])->toMatchArray(['prizeState' => 'review']);
});

it('refuses the prize of an account no longer a member’s, passing it on, and never gives it one', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    $missed = prizeWaiting($this->challenge, '2026-12-10 14:00:00');
    $missed->update(['prize' => EngagementChallengeEntry::MISSED]);
    $entry->user->update(['role' => 'moderator']);

    expect(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'NOT-THEIRS'))->toThrow(CannotManageEngagementException::class);

    app(DecideChallengePrizeAction::class)->refuse($this->admin, $entry, 'Now on the staff.');

    expect($entry->fresh()->prize)->toBe('rejected')->and($missed->fresh()->prize)->toBe('review');
    Notification::assertNotSentTo($entry->user, ChallengePrizeRefusedNotification::class);
});

it('emails a code as it is written, never read as Markdown', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'AB*CD*EF_G_H\\I`J`');

    Notification::assertSentTo($entry->user, ChallengePrizeGivenNotification::class, function (ChallengePrizeGivenNotification $notice) use ($entry): bool {
        $html = (string) $notice->toMail($entry->user)->render();

        return str_contains($html, 'AB*CD*EF_G_H\\I`J`') && ! str_contains($html, '<em>CD</em>');
    });

    // Its spaces kept as typed, two side by side too.
    $spaced = prizeWaiting($this->challenge, '2026-12-10 15:00:00');
    app(DecideChallengePrizeAction::class)->give($this->admin, $spaced, 'AB  CD');
    $html = (string) (new ChallengePrizeGivenNotification((int) $this->challenge->id, (int) $spaced->id))->toMail($spaced->user)->render();

    expect($html)->toContain('AB  CD')->toContain('white-space: pre-wrap');
});

it('refuses a code typed for two members at once, given only to the first', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    // Another administrator's same code written between this one's look and its write.
    EngagementChallengeCode::creating(function (EngagementChallengeCode $code): void {
        EngagementChallengeCode::query()->insertOrIgnore(['challenge_id' => $code->challenge_id, 'code' => Crypt::encryptString('RACE'), 'fingerprint' => $code->fingerprint, 'created_at' => now(), 'updated_at' => now()]);
    });

    expect(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'RACE'))
        ->toThrow(CannotManageEngagementException::class, 'This code was loaded or given already');
});

it('passes on the prize waiting of an account deleted', function () {
    Notification::fake();
    $deleted = prizeWaiting($this->challenge);
    $missed = prizeWaiting($this->challenge, '2026-12-10 14:00:00');
    $missed->update(['prize' => EngagementChallengeEntry::MISSED]);

    DB::transaction(fn () => app(ForgetAccountEngagementAction::class)->handle((int) $deleted->user_id));

    expect(EngagementChallengeEntry::query()->whereKey($deleted->id)->exists())->toBeFalse()
        ->and($missed->fresh()->prize)->toBe('review');
});

it('gives a prize only to an address the member confirmed, one changed since waiting for it', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    $entry->user->forceFill(['email' => 'new-address@example.com', 'email_verified_at' => null])->save();

    expect(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'MY-CODE'))->toThrow(CannotManageEngagementException::class, 'not confirmed')
        ->and($entry->fresh()->prize)->toBe('review');
    Notification::assertNothingSent();
});

it('emails a prize’s code only to an address confirmed when it goes out, and only the code of that prize', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'FIRST-CODE');
    $notice = new ChallengePrizeGivenNotification((int) $this->challenge->id, (int) $entry->id);

    expect($notice->via($entry->user->fresh()))->toBe(['database', 'mail']);

    // Their address changed after the prize was given, before the email went out: the code waits on their journey.
    $entry->user->forceFill(['email' => 'changed@example.com', 'email_verified_at' => null])->save();

    expect($notice->via($entry->user->fresh()))->toBe(['database']);

    // Queued while it was confirmed, sent after it changed: the job reads the member anew and sends no email.
    expect($notice->shouldSend($entry->user->fresh(), 'mail'))->toBeFalse()
        ->and($notice->shouldSend($entry->user->fresh(), 'database'))->toBeTrue();

    // A later prize of the same account and challenge — its entry made anew after the first was wiped — is its own: the
    // first prize's email, sent late, never carries the later code.
    $entry->user->forceFill(['email_verified_at' => now()])->save();
    $member = $entry->user;
    $entry->delete();
    $again = EngagementChallengeEntry::query()->create([
        'challenge_id' => $this->challenge->id, 'user_id' => $member->id, 'group' => 'shown', 'seen_at' => now(), 'joined_at' => now(),
        'consented_at' => now(), 'due_at' => now()->addDays(7), 'completed_at' => now(), 'prize' => EngagementChallengeEntry::IN_REVIEW,
    ]);
    app(DecideChallengePrizeAction::class)->give($this->admin, $again, 'LATER-CODE');

    expect($notice->toMail($member->fresh())->render()->toHtml())->not->toContain('LATER-CODE')
        ->and((new ChallengePrizeGivenNotification((int) $this->challenge->id, (int) $again->id))->toMail($member->fresh())->render()->toHtml())->toContain('LATER-CODE');
});

it('keeps a prize given to an account since deleted as given, never giving it again', function () {
    Notification::fake();
    $challenge = liveChallenge(['prize' => 'A $5 gift card', 'prizes' => 1, 'rules' => 'One a person.']);
    $winner = prizeWaiting($challenge);
    app(DecideChallengePrizeAction::class)->give($this->admin, $winner, 'THEIR-CODE');

    DB::transaction(fn () => app(ForgetAccountEngagementAction::class)->handle((int) $winner->user_id));

    // Their entry gone with the account, their code still given: the one prize is out.
    expect(EngagementChallengeCode::query()->sole())->given_at->not->toBeNull()->entry_id->toBeNull()
        ->and($challenge->fresh()->claimedPrizes())->toBe(1)
        ->and($challenge->fresh()->hasRoom(0, $challenge->fresh()->claimedPrizes()))->toBeFalse();
});

it('reads what waits for a check only once the account’s challenges are held, never passing a prize on twice', function () {
    Notification::fake();
    $deleted = prizeWaiting($this->challenge);
    $next = prizeWaiting($this->challenge, '2026-12-10 14:00:00');
    $after = prizeWaiting($this->challenge, '2026-12-10 15:00:00');
    EngagementChallengeEntry::query()->whereKey([$next->id, $after->id])->update(['prize' => EngagementChallengeEntry::MISSED]);
    // Refused just before the cleanup takes the challenge, passed on to the next: the cleanup finds nothing of theirs
    // waiting, and passes nothing on again.
    $refused = false;
    DB::listen(function ($query) use (&$refused, $deleted, $next): void {
        if (! $refused && str_contains(strtolower($query->sql), 'for update') && preg_match('/from\s+[`"]?engagement_challenges[`"]?\s/i', $query->sql) === 1) {
            $refused = true;
            EngagementChallengeEntry::query()->whereKey($deleted->id)->update(['prize' => EngagementChallengeEntry::REJECTED]);
            EngagementChallengeEntry::query()->whereKey($next->id)->update(['prize' => EngagementChallengeEntry::IN_REVIEW]);
        }
    });

    DB::transaction(fn () => app(ForgetAccountEngagementAction::class)->handle((int) $deleted->user_id));

    // Without row locks — SQLite — nothing was refused meanwhile, and the one waiting is passed on as ever.
    expect($next->fresh()->prize)->toBe('review')
        ->and($after->fresh()->prize)->toBe('missed');
});

it('holds the member before their entry as a prize is given, as an account’s cleanup does', function () {
    Notification::fake();
    $entry = prizeWaiting($this->challenge);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
    });
    // Row locks as each engine writes them; SQLite takes none, its statements in the same order all the same.
    $locked = fn (string $sql, string $kind): bool => DB::getDriverName() === 'sqlite' || str_contains($sql, $kind === 'share' ? 'for share' : 'for update') || ($kind === 'share' && str_contains($sql, 'lock in share mode'));

    app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'MY-CODE');

    $member = collect($statements)->search(fn (array $statement): bool => preg_match('/from\s+[`"]?users[`"]?\s/', $statement['sql']) === 1
        && in_array($entry->user_id, $statement['bindings'], false) && $locked($statement['sql'], 'share'));
    $held = collect($statements)->search(fn (array $statement): bool => str_contains($statement['sql'], 'engagement_challenge_entries') && $locked($statement['sql'], 'update'));

    expect($member)->not->toBeFalse()->and($held)->not->toBeFalse()->and($member)->toBeLessThan($held);
});

it('tells a code loaded before the app key changed, never loading nor giving it again', function () {
    Notification::fake();
    app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, 'OLD-CODE');
    $old = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
    $entry = prizeWaiting($this->challenge);

    expect(app(AddChallengeCodesAction::class)->handle($this->admin, $this->challenge, "OLD-CODE\nNEW-CODE"))->toBe(1)
        ->and(fn () => app(DecideChallengePrizeAction::class)->give($this->admin, $entry, 'OLD-CODE'))->toThrow(CannotManageEngagementException::class);
});
