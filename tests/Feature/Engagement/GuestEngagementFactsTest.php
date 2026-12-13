<?php

use App\Actions\Auth\ClaimAccountWithVerifiedEmailAction;
use App\Actions\Auth\ResetPasswordAction;
use App\Actions\Engagement\ClaimGuestEngagementFactsAction;
use App\Actions\Engagement\PurgeGuestEngagementFactsAction;
use App\Actions\Engagement\RecordEngagementFactAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Users\PurgeUnconfirmedAccountAction;
use App\Enums\EngagementSignal;
use App\Enums\SocialProvider;
use App\Enums\UnconfirmedAccountPurgeOutcome;
use App\Models\AccountBrowser;
use App\Models\EngagementFact;
use App\Models\User;
use App\Queries\Users\UnconfirmedAccountsQuery;
use App\Support\Auth\RecordMemberPlaceOnSignIn;
use App\Support\Auth\SocialIdentityNormalizer;
use App\Support\Engagement\ClaimGuestEngagementFactsOnSignIn;
use App\Support\Engagement\EngagementSubject;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Password;

/*
 * A guest's game and duel facts wait under their browser and become the
 * account's that signs up or in from it — on a later visit too — dated again
 * on the account's own day, the earlier of two alike kept. Those no account
 * takes go after the days a guest's waiting votes are kept, and an account's
 * go with the account (docs/architecture/engagement.md, "Guests").
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));
});

function guestFact(string $browser, EngagementSignal $signal, EngagementSubject $subject, string $at = '2026-12-10 10:00:00', array $filters = ['game' => 'eagle-eye']): bool
{
    return app(RecordEngagementFactAction::class)->forGuest($browser, $signal, $subject, CarbonImmutable::parse($at), null, $filters);
}

it('keeps a guest game facts under their browser, dated in UTC', function () {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');

    expect(guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 7), '2026-12-10 23:30:00'))->toBeTrue()
        ->and(guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 7)))->toBeFalse();

    $fact = EngagementFact::query()->sole();

    expect($fact->owner)->toBe('b:'.$browser)
        ->and($fact->user_id)->toBeNull()
        ->and($fact->local_day)->toBe('2026-12-10');
});

it('refuses a guest a fact only an account has, and a browser not named by its hash', function (string $browser, EngagementSignal $signal) {
    guestFact($browser, $signal, EngagementSubject::post(1), filters: []);
})->with([
    'a vote' => [str_repeat('a', 64), EngagementSignal::VoteCast],
    'not a hash' => ['GuestBrowserToken00000000000000000000001', EngagementSignal::GameStarted],
])->throws(Exception::class);

it('gives the browser facts to the account that signs in from it, on a later visit, on the account own days', function () {
    request()->setLaravelSession(app('session')->driver());
    $browser = asGuestBrowser();
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 7), '2026-12-08 23:30:00');
    guestFact($browser, EngagementSignal::DuelWon, EngagementSubject::of('duel', 3), '2026-12-09 12:00:00');
    $member = User::factory()->create();
    $member->forceFill(['timezone' => 'Europe/Berlin'])->save();

    event(new Login('web', $member, false));

    $facts = EngagementFact::query()->orderBy('id')->get();

    expect($facts)->toHaveCount(2)
        ->and($facts->pluck('owner')->unique()->all())->toBe(['u:'.$member->id])
        ->and($facts->pluck('user_id')->unique()->all())->toBe([$member->id])
        // Half past eleven at night in UTC was already the 9th in Berlin.
        ->and($facts->pluck('local_day')->all())->toBe(['2026-12-09', '2026-12-09']);
});

it('gives the browser facts to a new account at sign-up, confirmed or not', function () {
    request()->setLaravelSession(app('session')->driver());
    $browser = asGuestBrowser();
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1));
    $new = User::factory()->unverified()->create();

    event(new Registered($new));

    expect(EngagementFact::query()->where('signal', 'game.started')->sole()->user_id)->toBe($new->id);
});

it('keeps the earlier of two facts alike when the browser and the account both have one', function () {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    $member = User::factory()->create();
    $facts = app(RecordEngagementFactAction::class);
    // The account's own is later than the browser's for attempt 1, earlier for attempt 2.
    $facts->forMember($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 1), CarbonImmutable::parse('2026-12-10 09:00:00'), null, ['game' => 'eagle-eye']);
    $facts->forMember($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 2), CarbonImmutable::parse('2026-12-08 09:00:00'), null, ['game' => 'eagle-eye']);
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 1), '2026-12-09 09:00:00');
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 2), '2026-12-09 09:00:00');

    expect(app(ClaimGuestEngagementFactsAction::class)->handle($member, $browser))->toBe(1);

    expect(EngagementFact::query()->orderBy('subject')->get()->map(fn (EngagementFact $fact) => [$fact->owner, $fact->subject, $fact->occurred_at->toDateTimeString()])->all())
        ->toBe([
            ['u:'.$member->id, 'attempt:1', '2026-12-09 09:00:00'],
            ['u:'.$member->id, 'attempt:2', '2026-12-08 09:00:00'],
        ]);
});

it('gives nothing to a Persona, a member of staff, or an account deleted meanwhile', function (Closure $make) {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1));

    expect(app(ClaimGuestEngagementFactsAction::class)->handle($make(), $browser))->toBe(0)
        ->and(EngagementFact::query()->sole()->owner)->toBe('b:'.$browser);
})->with([
    'a Persona' => [fn () => User::factory()->persona()->create()],
    'an administrator' => [fn () => User::factory()->admin()->create()],
    'a deleted account' => [fn () => User::factory()->tombstoned()->create()],
]);

it('never stops a sign-in it cannot give the facts to, and leaves them waiting', function () {
    Exceptions::fake();
    request()->setLaravelSession(app('session')->driver());
    $browser = asGuestBrowser();
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1));
    // The claim's write fails once it has run: the claim is rolled back with it.
    DB::listen(function (QueryExecuted $query): void {
        if (preg_match('/\Ainsert\b.*?\binto\W+engagement_facts\W/i', $query->sql) === 1) {
            throw new RuntimeException('The database went away.');
        }
    });

    event(new Login('web', User::factory()->create(), false));

    expect(EngagementFact::query()->sole()->owner)->toBe('b:'.$browser);
    Exceptions::assertReported(RuntimeException::class);
});

it('deletes the guest facts no account took within the days guest votes are kept, and never an account fact', function () {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    $member = User::factory()->create();
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1), '2026-12-02 09:59:00');
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 2), '2026-12-03 10:01:00');
    app(RecordEngagementFactAction::class)->forMember($member, EngagementSignal::VoteCast, EngagementSubject::post(1), CarbonImmutable::parse('2026-11-01 10:00:00'));

    expect(app(PurgeGuestEngagementFactsAction::class)->handle(CarbonImmutable::now(), 7))->toBe(1)
        ->and(EngagementFact::query()->orderBy('id')->pluck('subject')->all())->toBe(['attempt:2', 'post:1']);
});

it('purges guest facts daily, by the days Settings → Guest votes keeps a guest votes', function () {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1), '2026-12-08 09:00:00');
    turnGuestVotesOn(['keep_days' => 1]);

    $this->artisan('engagement:purge-guest-facts')->expectsOutput('Deleted 1 guest fact.')->assertSuccessful();

    expect(EngagementFact::query()->exists())->toBeFalse();
});

it('deletes an account facts when it is deleted, and empties its time zone', function () {
    $member = User::factory()->create();
    $member->forceFill(['timezone' => 'Europe/Berlin'])->save();
    app(RecordEngagementFactAction::class)->forMember($member, EngagementSignal::VoteCast, EngagementSubject::post(1), CarbonImmutable::now());

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(EngagementFact::query()->exists())->toBeFalse()
        ->and($member->fresh()->timezone)->toBeNull();
});

it('deletes the guest facts of a browser the deleted account alone was known by', function () {
    $member = User::factory()->create();
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    AccountBrowser::factory()->create(['user_id' => $member->id, 'visitor_hash' => $browser]);
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1));

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(EngagementFact::query()->exists())->toBeFalse();
});

it('deletes the facts of an account purged for never confirming', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00'));
    $unconfirmed = User::factory()->unverified()->create();
    app(RecordEngagementFactAction::class)->forMember($unconfirmed, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1), CarbonImmutable::now(), null, ['game' => 'eagle-eye']);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));

    expect(app(PurgeUnconfirmedAccountAction::class)->handle((int) $unconfirmed->id, UnconfirmedAccountsQuery::cutoff()))->toBe(UnconfirmedAccountPurgeOutcome::Purged)
        ->and(EngagementFact::query()->exists())->toBeFalse();
});

it('lets go what a creator browser gathered, and the zone it named, when the owner of the address takes the account back', function (Closure $takeBack) {
    $account = User::factory()->unverified()->create(['email' => 'ivan@example.com']);
    $account->forceFill(['timezone' => 'Asia/Tokyo'])->save();
    app(RecordEngagementFactAction::class)->forMember($account, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1), CarbonImmutable::now(), null, ['game' => 'eagle-eye']);

    $takeBack($account);

    // What the owner does from now on is theirs: the account signed up, the address confirmed, Google linked.
    expect(EngagementFact::query()->where('signal', 'game.started')->exists())->toBeFalse()
        ->and(EngagementFact::query()->where('signal', 'account.registered')->where('user_id', $account->id)->exists())->toBeTrue()
        ->and($account->fresh()->timezone)->toBeNull();
})->with([
    'with Google' => [fn (User $account) => app(ClaimAccountWithVerifiedEmailAction::class)->execute($account, app(SocialIdentityNormalizer::class)->normalize(
        SocialProvider::Google,
        fakeSocialiteUser(['id' => 'g-1', 'email' => 'ivan@example.com', 'email_verified' => true, 'hd' => 'example.com']),
    ))],
    'by a password reset' => [fn (User $account) => app(ResetPasswordAction::class)->execute(['token' => Password::createToken($account), 'email' => $account->email, 'password' => 'a-long-new-password'])],
]);

it('records nothing more for an account once it is deleted', function () {
    $member = User::factory()->create();
    app(AnonymizeUserAccountAction::class)->execute($member);

    // A vote on a post the deleted member left, say: no fact comes back for them.
    expect(app(RecordEngagementFactAction::class)->forMember($member->fresh(), EngagementSignal::MyPostVoted, EngagementSubject::of('vote', 1), CarbonImmutable::now(), null, ['category' => 'General']))->toBeFalse()
        ->and(EngagementFact::query()->exists())->toBeFalse();
});

it('records nothing for an account deleted through another copy of it', function () {
    $member = User::factory()->create();
    $stale = User::query()->findOrFail($member->id);

    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(app(RecordEngagementFactAction::class)->forMember($stale, EngagementSignal::AuthorFollowed, EngagementSubject::user(5), CarbonImmutable::now()))->toBeFalse()
        ->and(EngagementFact::query()->exists())->toBeFalse();
});

it('leaves the account its own fact when the browser one went before the claim', function () {
    $browser = browserHashOf('GuestBrowserToken00000000000000000000001');
    $member = User::factory()->create();
    app(RecordEngagementFactAction::class)->forMember($member, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 1), CarbonImmutable::parse('2026-12-09 09:00:00'), null, ['game' => 'eagle-eye']);
    guestFact($browser, EngagementSignal::GameCompleted, EngagementSubject::of('attempt', 1), '2026-12-02 09:00:00');

    // The purge takes the browser's earlier fact first.
    app(PurgeGuestEngagementFactsAction::class)->handle(CarbonImmutable::now(), 7);

    expect(app(ClaimGuestEngagementFactsAction::class)->handle($member, $browser))->toBe(0)
        ->and(EngagementFact::query()->sole()->owner)->toBe('u:'.$member->id);
});

it('claims after the sign-in has recorded where the account is, so its facts are dated in that country', function () {
    $order = collect(Event::getRawListeners()[Registered::class])->map(fn (mixed $listener): mixed => is_string($listener) ? $listener : null)->filter()->values();

    expect($order->search(RecordMemberPlaceOnSignIn::class))->toBeLessThan($order->search(ClaimGuestEngagementFactsOnSignIn::class));
});

it('dates a new account claimed facts in the usual zone of the country it signed up from, before its browser names one', function () {
    geoDirectory();
    installGeoDatabase();
    $browser = asGuestBrowser();
    // 02:00 UTC on the 10th is still the evening of the 9th in New York.
    guestFact($browser, EngagementSignal::GameStarted, EngagementSubject::of('attempt', 1), '2026-12-10 02:00:00');

    $this->withServerVariables(['REMOTE_ADDR' => '216.160.83.56'])->post('/register', screenedSignUp())->assertRedirect();

    $member = User::query()->where('email', 'new@example.com')->sole();

    expect($member->timezone)->toBeNull()
        ->and($member->signup_country)->toBe('US')
        ->and(EngagementFact::query()->where('signal', 'game.started')->sole())
        ->user_id->toBe($member->id)
        ->local_day->toBe('2026-12-09');

    removeGeoDirectory($this);
});
