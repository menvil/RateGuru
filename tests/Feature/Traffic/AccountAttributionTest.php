<?php

use App\Actions\Auth\LinkSocialAccountAction;
use App\Actions\Auth\RegisterSocialUserAction;
use App\Actions\Auth\VerifyEmailAction;
use App\Actions\Traffic\RecordAccountBonusAction;
use App\Actions\Traffic\RecordAccountSignupAction;
use App\Data\Auth\SocialIdentity;
use App\Enums\AccountSignupMethod;
use App\Enums\AccountSignupPlace;
use App\Enums\AuthTrigger;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\SocialProvider;
use App\Enums\TrafficChannel;
use App\Enums\TrafficDevice;
use App\Enums\TrafficKnownReason;
use App\Exceptions\Auth\SocialAuthenticationException;
use App\Livewire\Games\PlayGame;
use App\Models\AccountAttribution;
use App\Models\AccountBrowser;
use App\Models\Game;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\ProjectSettings;
use App\Models\TrafficVisit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->token = str_repeat('a', 40);
    $this->hash = browserHashOf($this->token);
    $this->cookie = (string) config('games.visitor_cookie.name');
});

/** The one-round game, with this goal, finished by the browser holding the token. */
function finishGameIn(string $token, string $goal = 'account'): GameAttempt
{
    $draft = publishableGameDraft(1);
    $draft['flow']->forceFill(['goal' => $goal])->save();
    liveGame($draft);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), $token)
        ->test(PlayGame::class, ['slug' => $draft['game']->slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next');

    return GameAttempt::query()->latest('id')->firstOrFail();
}

function registerIn(string $token, string $email = 'new@example.com', string $page = '/posts/123'): User
{
    test()->withCookie((string) config('games.visitor_cookie.name'), $token)
        ->post('/register', ['name' => 'New Member', 'email' => $email, 'password' => 'password', 'password_confirmation' => 'password', 'age_terms' => '1'] + authModalFields('register', $page))
        ->assertRedirect();
    auth()->logout();

    return User::query()->where('email', $email)->sole();
}

it('credits a new account to the game its browser just finished, and counts it once confirmed', function () {
    $attempt = finishGameIn($this->token);

    $member = registerIn($this->token);
    $attribution = AccountAttribution::query()->sole();

    expect($attribution->user_id)->toBe($member->id)
        ->and($attribution->credited_attempt_id)->toBe($attempt->id)
        ->and($attribution->signup_method)->toBe(AccountSignupMethod::Email)
        ->and($attribution->signup_place)->toBe(AccountSignupPlace::Post)
        ->and($attribution->confirmed_at)->toBeNull()
        ->and($attempt->fresh()->goal_reached_at)->toBeNull()
        ->and(AccountBrowser::query()->where('user_id', $member->id)->where('visitor_hash', $this->hash)->exists())->toBeTrue();

    app(VerifyEmailAction::class)->execute($member, sha1($member->email));
    app(VerifyEmailAction::class)->execute($member->fresh(), sha1($member->email));

    expect($attribution->fresh()->confirmed_at)->not->toBeNull()
        ->and($attempt->fresh()->goal_reached_at)->not->toBeNull()
        ->and(GameEvent::query()->where('type', GameEventType::AccountConfirmed)->count())->toBe(1)
        ->and(GameEvent::query()->where('type', GameEventType::GoalReached)->count())->toBe(1);
});

it('credits one play with one account', function () {
    $attempt = finishGameIn($this->token);

    registerIn($this->token, 'first@example.com');
    registerIn($this->token, 'second@example.com');

    expect(AccountAttribution::query()->orderBy('id')->pluck('credited_attempt_id')->all())->toBe([$attempt->id, null]);
});

it('credits the paid click holding the browser, and gives it the account once confirmed', function () {
    recordTraffic();
    $click = TrafficVisit::factory()->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subHour()]);

    $member = registerIn($this->token, page: '/');
    $attribution = AccountAttribution::query()->sole();

    expect($attribution->credited_visit_id)->toBe($click->id)
        ->and($click->fresh()->signup_at)->not->toBeNull()
        ->and($click->fresh()->signup_method)->toBe(AccountSignupMethod::Email)
        ->and($click->fresh()->signup_after_seconds)->toBeGreaterThanOrEqual(3600)
        ->and($click->fresh()->account_at)->toBeNull();

    app(VerifyEmailAction::class)->execute($member, sha1($member->email));

    expect($click->fresh()->account_at)->not->toBeNull()
        ->and($click->fresh()->account_after_seconds)->toBeGreaterThanOrEqual(3600);
});

it('tells a click whose window closed that the account came late, and credits the unpaid visit instead', function () {
    recordTraffic();
    $expired = TrafficVisit::factory()->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subDays(9), 'holds_until' => now()->subDays(2)]);
    $unpaid = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subHour()]);

    registerIn($this->token);
    $attribution = AccountAttribution::query()->sole();

    expect($attribution->late)->toBeTrue()
        ->and($attribution->expired_visit_id)->toBe($expired->id)
        ->and($attribution->credited_visit_id)->toBe($unpaid->id)
        ->and($expired->fresh()->late_signup_at)->not->toBeNull()
        ->and($expired->fresh()->signup_at)->toBeNull();
});

it('credits the unpaid visit a game opened, and never takes the sign-in that follows the sign-up for a returning member', function () {
    recordTraffic();
    $game = Game::factory()->create();
    $unpaid = TrafficVisit::factory()->unpaid(TrafficChannel::Search)->create(['visitor_hash' => $this->hash, 'game_id' => $game->id, 'arrived_at' => now()->subHour(), 'opened_at' => now()->subHour()]);

    registerIn($this->token);

    expect(AccountAttribution::query()->sole()->credited_visit_id)->toBe($unpaid->id)
        ->and($unpaid->fresh())->signup_at->not->toBeNull()->login_at->toBeNull()->known->toBeFalse();
});

it('credits a new account to the browser’s game visit before a later visit to the rest of the site, and to that visit when no game was played', function () {
    recordTraffic(site: true);
    $game = Game::factory()->create();
    $played = TrafficVisit::factory()->unpaid(TrafficChannel::Search)->create(['visitor_hash' => $this->hash, 'game_id' => $game->id, 'arrived_at' => now()->subHours(2), 'last_seen_at' => now()->subHours(2), 'opened_at' => now()->subHours(2)]);
    // The feed and the sign-up page came after the game: the latest visits, but no game's.
    $feed = TrafficVisit::factory()->unpaid(TrafficChannel::Internal)->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subMinutes(10), 'last_seen_at' => now()->subMinutes(2), 'opened_at' => now()->subMinutes(10)]);

    registerIn($this->token);

    expect(AccountAttribution::query()->sole()->credited_visit_id)->toBe($played->id)
        ->and($played->fresh()->signup_at)->not->toBeNull()
        ->and($feed->fresh()->signup_at)->toBeNull();

    $other = str_repeat('b', 40);
    $onlyFeed = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => browserHashOf($other), 'arrived_at' => now()->subMinutes(10), 'last_seen_at' => now()->subMinutes(2), 'opened_at' => now()->subMinutes(10)]);
    // A game played more than 7 days ago no longer takes it.
    TrafficVisit::factory()->unpaid()->create(['visitor_hash' => browserHashOf($other), 'game_id' => $game->id, 'arrived_at' => now()->subDays(9), 'last_seen_at' => now()->subDays(8), 'opened_at' => now()->subDays(9)]);
    $member = registerIn($other, 'second@example.com');

    expect(AccountAttribution::query()->where('user_id', $member->id)->sole()->credited_visit_id)->toBe($onlyFeed->id)
        ->and($onlyFeed->fresh()->value_real)->toBe('0.00000000');
});

it('marks a sign-in and a sign-up form shown on the game visit before a later visit to the rest of the site', function () {
    recordTraffic(site: true);
    $existing = User::factory()->create(['password' => bcrypt('password')]);
    $played = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $this->hash, 'game_id' => Game::factory(), 'arrived_at' => now()->subHour(), 'opened_at' => now()->subHour()]);
    // The sign-in page itself, recorded as a visit to the rest of the site.
    $signInPage = TrafficVisit::factory()->unpaid(TrafficChannel::Internal)->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subMinute(), 'opened_at' => now()->subMinute()]);

    $this->withCookie($this->cookie, $this->token)->withHeaders(['User-Agent' => DESKTOP_CHROME_USER_AGENT])
        ->post(route('traffic.signal'), ['signal' => 'signup_form'])->assertNoContent();
    $this->withCookie($this->cookie, $this->token)->post('/login', ['email' => $existing->email, 'password' => 'password'])->assertRedirect();

    expect($played->fresh())->signup_form_at->not->toBeNull()->login_at->not->toBeNull()->known_reason->toBe(TrafficKnownReason::Login)
        ->and($signInPage->fresh())->signup_form_at->toBeNull()->login_at->toBeNull();
});

it('confirms an account signed up through Google at once', function () {
    $member = app(RegisterSocialUserAction::class)->execute(new SocialIdentity(SocialProvider::Google, 'g-1', 'g@example.com', 'Gina', null, false));
    $attribution = AccountAttribution::query()->where('user_id', $member->id)->sole();

    expect($attribution->signup_method)->toBe(AccountSignupMethod::Google)
        ->and($attribution->confirmed_at)->not->toBeNull();
});

it('confirms a new account when it links a Google account that proves its address', function () {
    $attempt = finishGameIn($this->token);
    $member = registerIn($this->token);

    app(LinkSocialAccountAction::class)->execute($member, new SocialIdentity(SocialProvider::Google, 'g-2', (string) $member->email, 'New Member', null, true));

    expect(AccountAttribution::query()->sole()->confirmed_at)->not->toBeNull()
        ->and($attempt->fresh()->goal_reached_at)->not->toBeNull();
});

it('never confirms a new account through a Google account that proves nothing about its address', function () {
    $attempt = finishGameIn($this->token);
    $member = registerIn($this->token);

    expect(fn () => app(LinkSocialAccountAction::class)->execute($member, new SocialIdentity(SocialProvider::Google, 'g-2', 'new@example.com', 'New Member', null, false)))
        ->toThrow(SocialAuthenticationException::class);

    expect(AccountAttribution::query()->sole()->confirmed_at)->toBeNull()
        ->and($attempt->fresh()->goal_reached_at)->toBeNull()
        ->and($member->socialAccounts()->count())->toBe(0);
});

it('confirms a new account that links Google even when the security email cannot be sent', function () {
    $member = registerIn($this->token);
    Notification::shouldReceive('send')->andThrow(new RuntimeException('The mail queue is down.'));

    // An unconfirmed account gains only an identity that proves its own address.
    expect(fn () => app(LinkSocialAccountAction::class)->execute($member, new SocialIdentity(SocialProvider::Google, 'g-3', (string) $member->email, 'New Member', null, true)))
        ->toThrow(RuntimeException::class, 'The mail queue is down.');

    expect(AccountAttribution::query()->sole()->confirmed_at)->not->toBeNull();
});

it('credits a new account only to a flow whose goal takes it', function () {
    $attempt = finishGameIn($this->token, 'shared');
    $member = registerIn($this->token);

    app(VerifyEmailAction::class)->execute($member, sha1($member->email));

    expect($attempt->fresh()->goal_reached_at)->toBeNull()
        ->and(GameEvent::query()->where('type', GameEventType::AccountConfirmed)->count())->toBe(1);
});

it('counts a sign-in to an existing confirmed account for the goal “Account confirmed”', function () {
    recordTraffic();
    $existing = User::factory()->create(['password' => bcrypt('password')]);
    $attempt = finishGameIn($this->token);
    $visit = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $this->hash]);

    $this->withCookie($this->cookie, $this->token)->post('/login', ['email' => $existing->email, 'password' => 'password'])->assertRedirect();

    expect($attempt->fresh()->goal_reached_at)->not->toBeNull()
        ->and($visit->fresh()->login_at)->not->toBeNull()
        ->and($visit->fresh()->known)->toBeTrue()
        ->and($visit->fresh()->known_reason)->toBe(TrafficKnownReason::Login)
        ->and(AccountAttribution::query()->count())->toBe(0)
        ->and(AccountBrowser::query()->where('user_id', $existing->id)->where('visitor_hash', $this->hash)->exists())->toBeTrue();
});

it('never counts a sign-in to an existing account for the goal “New account”, in the browser that played the game', function () {
    recordTraffic();
    $existing = User::factory()->create(['password' => bcrypt('password')]);
    $attempt = finishGameIn($this->token, 'new_account');

    $this->withCookie($this->cookie, $this->token)->post('/login', ['email' => $existing->email, 'password' => 'password'])->assertRedirect();

    expect($existing->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($attempt->fresh()->goal_reached_at)->toBeNull();
});

it('keeps a paid click that brought an account when another account signs in on the same browser', function () {
    recordTraffic();
    $click = TrafficVisit::factory()->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subHour(), 'holds_until' => now()->addDays(7), 'opened_at' => now()->subHour()]);
    registerIn($this->token);
    $existing = User::factory()->create(['password' => bcrypt('password')]);

    $this->withCookie($this->cookie, $this->token)->post('/login', ['email' => $existing->email, 'password' => 'password'])->assertRedirect();

    expect($click->fresh())->signup_at->not->toBeNull()->login_at->toBeNull()->known->toBeFalse();
});

it('records the first post within 30 days and a return on another day, once each', function () {
    recordTraffic();
    $click = TrafficVisit::factory()->create(['visitor_hash' => $this->hash]);
    $member = registerIn($this->token);
    $bonuses = app(RecordAccountBonusAction::class);

    $bonuses->returned($member->id, now()->addHours(2)->toImmutable());
    expect(AccountAttribution::query()->sole()->returned_at)->toBeNull();

    $bonuses->firstPost($member->id, now()->addDays(3)->toImmutable());
    $bonuses->firstPost($member->id, now()->addDays(4)->toImmutable());
    $bonuses->returned($member->id, now()->addDay()->addHours(9)->toImmutable());

    $attribution = AccountAttribution::query()->sole();

    expect($attribution->first_post_at->toDateString())->toBe(now()->addDays(3)->toDateString())
        ->and($attribution->returned_at)->not->toBeNull()
        ->and($click->fresh()->post_published_at)->not->toBeNull()
        ->and($click->fresh()->returned_at)->not->toBeNull();
});

it('keeps a return on the account’s record and on its visit together: a mark that fails undoes both, to be tried again', function () {
    recordTraffic();
    $click = TrafficVisit::factory()->create(['visitor_hash' => $this->hash]);
    $member = registerIn($this->token);
    $at = now()->addDay()->addHours(9)->toImmutable();
    $failing = true;
    // Marking the visit fails once, after the account's record was written.
    DB::listen(function (QueryExecuted $query) use (&$failing): void {
        if ($failing && str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'traffic_visits')) {
            $failing = false;

            throw new RuntimeException('The visit cannot be marked.');
        }
    });

    expect(fn () => app(RecordAccountBonusAction::class)->returned($member->id, $at))->toThrow(RuntimeException::class, 'The visit cannot be marked.')
        ->and(AccountAttribution::query()->sole()->returned_at)->toBeNull()
        ->and($click->fresh()->returned_at)->toBeNull();

    app(RecordAccountBonusAction::class)->returned($member->id, $at);

    expect(AccountAttribution::query()->sole()->returned_at)->not->toBeNull()
        ->and($click->fresh()->returned_at)->not->toBeNull();
});

it('looks for a return again once the account is old enough, not only the next day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 20:00:00'));
    recordTraffic();
    $member = registerIn($this->token);
    $member->forceFill(['email_verified_at' => now()])->save();

    // 01:00 the next day: another day, but only five hours on. 10:00: fourteen hours on — a return.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 01:00:00'));
    $this->actingAs($member)->get('/')->assertOk();
    expect(AccountAttribution::query()->sole()->returned_at)->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00'));
    $this->get('/')->assertOk();
    expect(AccountAttribution::query()->sole()->returned_at)->not->toBeNull();
});

it('looks for a return again the same day when looking failed, and once a day when it did not', function () {
    Exceptions::fake();
    $member = User::factory()->create();
    AccountAttribution::factory()->create(['user_id' => $member->id, 'signed_up_at' => now()->subDay()->subHours(2)]);
    $failing = true;
    $looks = 0;
    DB::listen(function (QueryExecuted $query) use (&$failing, &$looks): void {
        if (! str_contains($query->sql, 'account_attributions') || ! str_contains($query->sql, 'returned_at')) {
            return;
        }

        if (str_starts_with(strtolower($query->sql), 'select')) {
            $looks++;
        }

        if ($failing && str_starts_with(strtolower($query->sql), 'update')) {
            $failing = false;

            throw new RuntimeException('The return cannot be written.');
        }
    });

    $this->actingAs($member)->get('/')->assertOk();
    expect(AccountAttribution::query()->sole()->returned_at)->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The return cannot be written.');

    $this->get('/')->assertOk();
    expect(AccountAttribution::query()->sole()->returned_at)->not->toBeNull()
        ->and($looks)->toBe(2);

    $this->get('/')->assertOk();
    expect($looks)->toBe(2);
});

it('counts no first post after 30 days', function () {
    $member = registerIn($this->token);

    app(RecordAccountBonusAction::class)->firstPost($member->id, now()->addDays(31)->toImmutable());

    expect(AccountAttribution::query()->sole()->first_post_at)->toBeNull();
});

it('marks the visit that saw a sign-up form in the game', function () {
    recordTraffic();
    $draft = publishableGameDraft(1);
    liveGame($draft);
    $visit = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $this->hash, 'game_id' => $draft['game']->id]);

    $play = Livewire::withCookie($this->cookie, $this->token)->test(PlayGame::class, ['slug' => $draft['game']->slug])
        ->call('init')->call('continue');
    GameAttempt::query()->sole()->forceFill(['traffic_visit_id' => $visit->id])->save();
    $play->call('choose', 0)->call('next');

    expect($visit->fresh()->signup_form_at)->not->toBeNull()
        // The game's own form: opened by it, the registration form shown.
        ->and($visit->fresh())->auth_trigger->toBe(AuthTrigger::GameForm)->register_form_at->not->toBeNull();
});

it('marks no sign-up form on a Duel version\'s result that shows none', function () {
    recordTraffic();
    $draft = publishableGameDraft(1);
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($draft, 'Duel A', $persona, 1);
    addDuelStep($draft, "{$persona->id}:{$set->id}")->forceFill(['settings' => [...GameFlowStepType::Duel->defaultSettings(), 'rungs' => "{$persona->id}:{$set->id}", 'save_screens' => 'ladder,win,lose']])->save();
    liveDuelGame($draft);
    $visit = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $this->hash, 'game_id' => $draft['game']->id]);

    $play = Livewire::withCookie($this->cookie, $this->token)->test(PlayGame::class, ['slug' => $draft['game']->slug])
        ->call('init')->call('continue');
    GameAttempt::query()->sole()->forceFill(['traffic_visit_id' => $visit->id])->save();
    $play->call('choose', 0)->call('next')->assertDontSee('data-testid="game-signup"', false);

    expect($visit->fresh()->signup_form_at)->toBeNull();
});

it('marks the visit that met a Duel\'s gate as one that saw a sign-up form', function () {
    recordTraffic();
    $draft = publishableGameDraft(1);
    $alex = User::factory()->persona()->create();
    $boss = User::factory()->persona()->create();
    $first = duelSetAnsweredBy($draft, 'Duel A', $alex, 0);
    $last = duelSetAnsweredBy($draft, 'Duel B', $boss, 1);
    // No save block anywhere: only the gate asks.
    addDuelStep($draft, "{$alex->id}:{$first->id},{$boss->id}:{$last->id}")->forceFill(['settings' => [...GameFlowStepType::Duel->defaultSettings(), 'rungs' => "{$alex->id}:{$first->id},{$boss->id}:{$last->id}", 'save_screens' => '']])->save();
    liveDuelGame($draft);
    $visit = TrafficVisit::factory()->unpaid()->create(['visitor_hash' => $this->hash, 'game_id' => $draft['game']->id]);

    $play = Livewire::withCookie($this->cookie, $this->token)->test(PlayGame::class, ['slug' => $draft['game']->slug])
        ->call('init')->call('continue');
    GameAttempt::query()->sole()->forceFill(['traffic_visit_id' => $visit->id])->save();
    $play->call('choose', 0)->call('next')->call('acceptDuel')->call('fight')->call('choose', 0, 0)->call('next');

    expect($visit->fresh()->signup_form_at)->toBeNull();

    $play->call('fight')->assertSeeHtml('data-duel-phase="gate"');

    expect($visit->fresh()->signup_form_at)->not->toBeNull();
});

it('issues no visitor cookie on sign-up while visits are not recorded', function () {
    $this->post('/register', ['name' => 'New Member', 'email' => 'quiet@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'age_terms' => '1'])
        ->assertCookieMissing($this->cookie);

    expect(AccountAttribution::query()->sole()->visitor_hash)->toBeNull();
});

it('notices a new account coming back on another day, from any page', function () {
    $member = User::factory()->create();
    AccountAttribution::factory()->create(['user_id' => $member->id, 'signed_up_at' => now()->subDay()->subHours(2)]);

    $this->actingAs($member)->get('/')->assertOk();

    expect(AccountAttribution::query()->sole()->returned_at)->not->toBeNull();
});

it('copies what Retention reads of the click and the play an account is credited to in the write that credits them', function () {
    recordTraffic();
    $attempt = finishGameIn($this->token);
    $click = TrafficVisit::factory()->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subHour(), 'source_key' => 'paid:9', 'device' => 'mobile']);
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^(insert into|update) .account_attributions/i', $query->sql) === 1) {
            $writes[] = strtolower(strtok($query->sql, ' '));
        }
    });

    registerIn($this->token);

    expect(AccountAttribution::query()->sole())
        ->credited_visit_id->toBe($click->id)
        ->credited_attempt_id->toBe($attempt->id)
        ->credited_source_key->toBe('paid:9')
        ->credited_device->toBe(TrafficDevice::Mobile)
        ->credited_game_id->toBe($attempt->game_id)
        ->and($writes)->toBe(['insert']);
});

it('copies the source and device of the unpaid visit an account is credited to, and no game when it is credited to no play', function () {
    recordTraffic();
    $unpaid = TrafficVisit::factory()->unpaid(TrafficChannel::Referral)->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subHour(), 'source_key' => 'reddit:organic', 'device' => 'desktop']);

    registerIn($this->token);

    expect(AccountAttribution::query()->sole())
        ->credited_visit_id->toBe($unpaid->id)
        ->credited_source_key->toBe('reddit:organic')
        ->credited_device->toBe(TrafficDevice::Desktop)
        ->credited_game_id->toBeNull();
});

it('copies nothing for an account signed up in no known browser, and what an account signed up through Google is credited to as it is confirmed at once', function () {
    $click = TrafficVisit::factory()->create(['visitor_hash' => $this->hash, 'arrived_at' => now()->subHour(), 'source_key' => 'paid:4', 'device' => 'desktop']);
    $nowhere = User::factory()->create();
    $google = User::factory()->create();

    app(RecordAccountSignupAction::class)->handle($nowhere, null, AccountSignupMethod::Email, AccountSignupPlace::Feed, CarbonImmutable::now());
    app(RecordAccountSignupAction::class)->handle($google, $this->hash, AccountSignupMethod::Google, AccountSignupPlace::Game, CarbonImmutable::now());

    expect(AccountAttribution::query()->where('user_id', $nowhere->id)->sole())
        ->credited_visit_id->toBeNull()
        ->credited_source_key->toBeNull()
        ->credited_device->toBeNull()
        ->credited_game_id->toBeNull()
        ->and(AccountAttribution::query()->where('user_id', $google->id)->sole())
        ->confirmed_at->not->toBeNull()
        ->credited_visit_id->toBe($click->id)
        ->credited_source_key->toBe('paid:4')
        ->credited_device->toBe(TrafficDevice::Desktop);
});
