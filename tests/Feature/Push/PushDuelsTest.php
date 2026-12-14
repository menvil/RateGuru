<?php

use App\Actions\Games\ApplyGameTrafficAction;
use App\Actions\Push\SendQueuedPushesAction;
use App\Actions\Push\TellPlayersAboutDuelAction;
use App\Enums\GameAudience;
use App\Enums\GameStatus;
use App\Enums\PushAudience;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\UserRole;
use App\Filament\Resources\Games\Pages\GameVersions;
use App\Livewire\Games\PlayGame;
use App\Models\GameAttempt;
use App\Models\GameDuel;
use App\Models\GameVersion;
use App\Models\PushCampaign;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use App\Models\TrafficSource;
use App\Models\User;
use App\Support\Games\Play\GameSessionAttempts;
use App\Support\Games\Traffic\TrafficScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The duel pushes (docs/architecture/push.md, "Duel pushes"): a rematch the
 * evening after a lost fight, its signed link resuming the attempt for its
 * own browser, and "Tell players about a new duel" on a version that brings a
 * new rival.
 */

const DUEL_PUSH_BROWSER = 'duelpushbrowser0000000000000000000000001';

beforeEach(function () {
    bindFakeHostResolver(['fcm.googleapis.com' => ['142.250.74.42']]);
    $this->draft = publishableGameDraft(2);
    $this->alex = User::factory()->persona()->create(['username' => 'alex']);
    $this->first = duelSetAnsweredBy($this->draft, 'Duel A', $this->alex, 1);
    $this->rematchSet = duelSetAnsweredBy($this->draft, 'Rematch', $this->alex, 1);
    $this->step = addDuelStep($this->draft, "{$this->alex->id}:{$this->first->id}", (string) $this->rematchSet->id);
    $this->version = liveDuelGame($this->draft);
});

/** The guest in the duel's browser loses their first fight, at this moment in UTC. */
function loseDuelAt(string $utc): GameAttempt
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    $play = playToResult(test()->draft['game']->slug, 2, DUEL_PUSH_BROWSER)->call('acceptDuel')->call('fight');

    for ($round = 0; $round < 2; $round++) {
        $play->call('choose', 1, $round)->call('next');
    }

    $play->assertSeeHtml('data-duel-phase="lost"');

    return GameAttempt::query()->sole();
}

it('offers a rematch the evening after a lost fight, naming the rival and the score, once', function () {
    pushReady();
    loseDuelAt('2026-12-11 15:00');
    guestPushDevice(DUEL_PUSH_BROWSER);

    expect(planDailyPushesAt('2026-12-11 18:30'))->toBe(0)
        ->and(planDailyPushesAt('2026-12-12 18:30'))->toBe(1);

    $push = PushDelivery::query()->sole();

    expect($push->kind)->toBe(PushKind::Rematch)
        ->and($push->title)->toBe('@alex is waiting for a rematch')
        ->and($push->body)->toBe('Last time it was 0 : 1. One more try with new posts?')
        ->and($push->url)->toStartWith('/push/rematch/'.GameAttempt::query()->sole()->public_id.'?expires=')
        ->and(planDailyPushesAt('2026-12-13 18:30'))->toBe(0);
});

it('offers no rematch once the rival\'s rematches are spent, nor to anyone else\'s browser', function () {
    pushReady();
    changeDuelSettings($this->version, ['settings' => [...$this->version->read()->toArray()['flow']['steps'][3]['settings'], 'rematches' => 0]]);
    loseDuelAt('2026-12-11 15:00');
    guestPushDevice(DUEL_PUSH_BROWSER);
    guestPushDevice('someoneelsesbrowser000000000000000000001');

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(0);
});

it('resumes the lost attempt from the rematch link for its own browser, long after the usual hours', function () {
    $attempt = loseDuelAt('2026-12-11 08:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:05', 'UTC'));
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)
        ->test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->assertDontSeeHtml('data-duel-phase="lost"');

    $this->withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)->get($link)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)
        ->test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->assertSeeHtml('data-duel-phase="lost"')
        ->assertSeeHtml('data-testid="game-duel-rematch"');
});

it('resumes the attempt the rematch link names over a newer one started before the link was followed', function () {
    $attempt = loseDuelAt('2026-12-11 08:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));
    $newer = GameAttempt::factory()->create(['game_id' => $attempt->game_id, 'version_id' => $attempt->version_id, 'visitor_hash' => $attempt->visitor_hash, 'last_activity_at' => now()]);
    GameSessionAttempts::remember(session()->driver(), $newer->public_id);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:05', 'UTC'));
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);

    $this->withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)->get($link)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)
        ->test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->assertSeeHtml('data-duel-phase="lost"');
});

it('starts the game afresh for a browser the attempt isn\'t, and from a link not signed or out of time', function () {
    $attempt = loseDuelAt('2026-12-11 08:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:05', 'UTC'));
    session()->flush();
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);
    $browser = (string) config('games.visitor_cookie.name');

    $this->withCookie($browser, 'anotherbrowser00000000000000000000000001')->get($link)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    expect(session('games.resume_grants'))->toBeNull();

    $this->withCookie($browser, DUEL_PUSH_BROWSER)->get('/push/rematch/'.$attempt->public_id)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    expect(session('games.resume_grants'))->toBeNull();

    // The push that opens the link outlives it: a late tap still reaches the game, not an error.
    $this->travelTo(CarbonImmutable::parse('2026-12-19 19:06', 'UTC'));

    $this->withCookie($browser, DUEL_PUSH_BROWSER)->get($link)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    expect(session('games.resume_grants'))->toBeNull()
        ->and($this->get('/push/rematch/nosuchattempt')->assertRedirect('/'))->not->toBeNull();
});

it('resumes nothing from the rematch link once its rematch is no longer on offer', function () {
    $attempt = loseDuelAt('2026-12-11 08:00');
    // The rematch was fought since, and won: the loss is no longer the attempt's last fight.
    GameDuel::query()->sole()->replicate()->forceFill(['status' => 'won', 'is_rematch' => true])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:05', 'UTC'));
    session()->flush();
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);

    $this->withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)->get($link)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    expect(session('games.resume_grants'))->toBeNull();
});

it('sends a rematch of a loss played as a guest only to that browser\'s devices, though its member has more', function () {
    pushReady();
    loseDuelAt('2026-12-11 15:00');
    $member = User::factory()->create();
    $there = guestPushDevice(DUEL_PUSH_BROWSER, ['user_id' => $member->id]);
    guestPushDevice('phonebrowser0000000000000000000000000001', ['user_id' => $member->id]);

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->only(['subscription_id', 'kind']))->toBe(['subscription_id' => $there->id, 'kind' => PushKind::Rematch]);
});

/** A second version whose Duel brings a new rival, in traffic. */
function versionWithNewRival(): GameVersion
{
    $nina = User::factory()->persona()->create(['username' => 'nina']);
    $ninaSet = duelSetAnsweredBy(test()->draft, 'Duel N', $nina, 2);
    test()->step->forceFill(['settings' => [...test()->step->settings, 'rungs' => test()->alex->id.':'.test()->first->id.','.$nina->id.':'.$ninaSet->id]])->save();

    return playableVersion(test()->draft, frozenDuelVersion(test()->draft, 2));
}

it('tells players who lost here about a version\'s new rival, once, unless they played it', function () {
    pushReady();
    loseDuelAt('2026-12-08 15:00');
    $loser = guestPushDevice(DUEL_PUSH_BROWSER);
    $stranger = guestPushDevice('strangerbrowser0000000000000000000000001');
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $this->actingAs($this->draft['admin']);

    Livewire::test(GameVersions::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-versions-tell-players"')
        ->assertSee('V2 brings @nina')
        ->assertSee('A new duel in '.$this->draft['game']->title)
        ->set('tellAudience', 'lost')
        ->call('tellPlayers', $version->id)
        ->assertSee('V2 and @nina: telling “Lost a fight in this game”');

    $campaign = PushCampaign::query()->sole();

    expect($campaign->audience)->toBe(PushAudience::Lost)
        ->and($campaign->rival)->toBe('@nina')
        ->and(planDailyPushesAt('2026-12-12 18:30'))->toBe(1);

    $push = PushDelivery::query()->sole();

    expect($push->subscription_id)->toBe($loser->id)
        ->and($push->kind)->toBe(PushKind::NewDuel)
        ->and($push->title)->toBe('A new duel in '.$this->draft['game']->title)
        ->and($push->body)->toStartWith('@nina is waiting')
        ->and($push->url)->toBe('/games/'.$this->draft['game']->slug)
        ->and(planDailyPushesAt('2026-12-13 18:30'))->toBe(0)
        ->and(PushDelivery::query()->where('subscription_id', $stranger->id)->exists())->toBeFalse();
});

it('tells everyone who hasn\'t played the new version, and nobody once the campaign is over', function () {
    pushReady();
    $version = versionWithNewRival();
    $played = guestPushDevice('playednewversion000000000000000000000001');
    GameAttempt::factory()->create(['game_id' => $this->draft['game']->id, 'version_id' => $version->id, 'visitor_hash' => $played->visitor_hash]);
    $fresh = guestPushDevice('freshbrowser0000000000000000000000000001');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->subscription_id)->toBe($fresh->id);

    PushDelivery::query()->delete();
    planDailyPushesAt('2026-12-15 18:30');

    expect(PushDelivery::query()->where('kind', PushKind::NewDuel)->exists())->toBeFalse();
});

it('offers no card for a version without a new rival, and refuses to tell twice', function () {
    pushReady();
    $this->actingAs($this->draft['admin']);

    Livewire::test(GameVersions::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-versions-tell-players"');

    $version = versionWithNewRival();
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Played, CarbonImmutable::now());

    expect(fn () => app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Played, CarbonImmutable::now()))
        ->toThrow(ValidationException::class, 'Players were already told about this version.');

    $same = frozenDuelVersion($this->draft, 3);

    expect(TellPlayersAboutDuelAction::newRivals($same))->toBe([]);
});

it('sends a signed-out member through sign-in from the rematch link, and resumes their attempt after it', function () {
    $member = User::factory()->create();
    $this->actingAs($member);
    loseDuelAt('2026-12-11 08:00');
    $attempt = GameAttempt::query()->sole();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:05', 'UTC'));
    auth()->logout();
    session()->flush();
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $attempt->public_id], absolute: false);

    expect($attempt->user_id)->toBe($member->id);

    $this->get($link)->assertRedirect('/login');

    $this->actingAs($member)->get($link)->assertRedirect('/games/'.$this->draft['game']->slug);

    Livewire::actingAs($member)->test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->assertSeeHtml('data-duel-phase="lost"');
});

it('offers no rematch for a loss when the person played the game again since, under their account', function () {
    pushReady();
    $lost = loseDuelAt('2026-12-11 15:00');
    $member = User::factory()->create();
    guestPushDevice(DUEL_PUSH_BROWSER, ['user_id' => $member->id]);
    GameAttempt::factory()->create(['game_id' => $lost->game_id, 'version_id' => $lost->version_id, 'user_id' => $member->id, 'visitor_hash' => null]);

    planDailyPushesAt('2026-12-12 18:30');

    expect(PushDelivery::query()->where('kind', PushKind::Rematch)->exists())->toBeFalse();
});

it('tells only the audiences the version holds all the traffic of', function () {
    pushReady();
    loseDuelAt('2026-12-08 15:00');
    $guest = guestPushDevice(DUEL_PUSH_BROWSER);
    $version = versionWithNewRival();
    app(ApplyGameTrafficAction::class)->handle($this->draft['admin'], $this->draft['game']->fresh(), GameAudience::Anonymous, [$this->version->id => 50, $version->id => 50]);
    $member = User::factory()->create();
    $memberDevice = PushSubscription::factory()->create(['user_id' => $member->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-12 10:00', 'UTC')]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $campaign = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect($campaign->reaches)->toBe(['authenticated'])
        ->and(planDailyPushesAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->subscription_id)->toBe($memberDevice->id)
        ->and(PushDelivery::query()->where('subscription_id', $guest->id)->exists())->toBeFalse();
});

it('offers a newer version\'s rival while an earlier one is still being told, and ends that campaign once told', function () {
    pushReady();
    $second = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $earlier = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $second, PushAudience::Everyone, CarbonImmutable::now());
    $omar = User::factory()->persona()->create(['username' => 'omar']);
    $omarSet = duelSetAnsweredBy($this->draft, 'Duel O', $omar, 2);
    $this->step->forceFill(['settings' => [...$this->step->settings, 'rungs' => $this->step->settings['rungs'].','.$omar->id.':'.$omarSet->id]])->save();
    $third = playableVersion($this->draft, frozenDuelVersion($this->draft, 3));
    $this->actingAs($this->draft['admin']);

    Livewire::test(GameVersions::class, ['record' => $this->draft['game']->id])
        ->assertSeeHtml('data-testid="game-versions-tell-players-running"')
        ->assertSee('V3 brings @omar')
        ->call('tellPlayers', $third->id)
        ->assertSee('V3 and @omar: telling');

    expect($earlier->refresh()->ends_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and(PushCampaign::query()->where('version_id', $third->id)->sole()->rival)->toBe('@omar');
});

it('leaves guests out while a traffic source still sends them to another version', function () {
    pushReady();
    $version = versionWithNewRival();
    $source = TrafficSource::factory()->create(['name' => 'Ads', 'link_key' => 'ads']);
    gameSplit(['admin' => $this->draft['admin'], 'game' => $this->draft['game']->fresh()], TrafficScope::source($source->id), [$this->version->id => 100]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));

    $campaign = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect($campaign->reaches)->toBe(['authenticated']);
});

it('drops a queued rematch the person already played before it went', function () {
    pushReady();
    Http::fake();
    loseDuelAt('2026-12-11 15:00');
    $device = guestPushDevice(DUEL_PUSH_BROWSER);
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    GameDuel::query()->forceCreate(['attempt_id' => GameAttempt::query()->sole()->id, 'rung' => 0, 'persona_user_id' => $this->alex->id, 'set_key' => 'c'.$this->rematchSet->id, 'target' => 1, 'is_rematch' => true, 'status' => 'started', 'rounds_answered' => 0, 'player_matches' => 0, 'started_at' => now()]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled)
        ->and($push->subject)->toStartWith('rematch:')
        ->and($device->id)->toBe($push->subscription_id);
    Http::assertNothingSent();
});

it('tells nobody more, and drops a queued new-duel push, once the version no longer gets the audience\'s traffic', function () {
    pushReady();
    Http::fake();
    $version = versionWithNewRival();
    guestPushDevice('rolledbackbrowser00000000000000000000001');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $campaign = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    app(ApplyGameTrafficAction::class)->handle($this->draft['admin'], $this->draft['game']->fresh(), GameAudience::Anonymous, [$this->version->id => 100]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($campaign->reaches)->toContain('anonymous')
        ->and($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled)
        ->and($push->subject)->toBe($campaign->subject())
        ->and(planDailyPushesAt('2026-12-13 18:30'))->toBe(0);
    Http::assertNothingSent();
});

it('drops a queued new-duel push once its person played the version before it went', function () {
    pushReady();
    Http::fake();
    $version = versionWithNewRival();
    $device = guestPushDevice('playsbeforeitgoes00000000000000000000001');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    GameAttempt::factory()->create(['game_id' => $this->draft['game']->id, 'version_id' => $version->id, 'visitor_hash' => $device->visitor_hash]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled)
        ->and($push->subject)->toStartWith('new_duel:');
    Http::assertNothingSent();
});

it('drops a queued rematch once its person started the game again before it went', function () {
    pushReady();
    Http::fake();
    $lost = loseDuelAt('2026-12-11 15:00');
    guestPushDevice(DUEL_PUSH_BROWSER);
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    GameAttempt::factory()->create(['game_id' => $lost->game_id, 'version_id' => $lost->version_id, 'visitor_hash' => $lost->visitor_hash]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('resumes the attempt of the rematch link followed last, of two followed within the hour', function () {
    $lost = loseDuelAt('2026-12-11 08:00');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));
    $other = GameAttempt::factory()->create(['game_id' => $lost->game_id, 'version_id' => $lost->version_id, 'visitor_hash' => $lost->visitor_hash, 'last_activity_at' => now()->subDays(2)]);
    GameSessionAttempts::remember(session()->driver(), $other->public_id);
    GameSessionAttempts::grantResume(session()->driver(), $other->public_id, CarbonImmutable::now());
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:05', 'UTC'));
    $link = URL::temporarySignedRoute('push.rematch', now()->addDays(7), ['attempt' => $lost->public_id], absolute: false);

    $this->withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)->get($link)
        ->assertRedirect('/games/'.$this->draft['game']->slug);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), DUEL_PUSH_BROWSER)
        ->test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->assertSeeHtml('data-duel-phase="lost"');
});

it('keeps a rematch link followed again among the five the session lets back in', function () {
    $session = session()->driver();
    $at = CarbonImmutable::parse('2026-12-12 19:00', 'UTC');

    foreach (['a', 'b', 'c', 'd', 'e'] as $minute => $attempt) {
        GameSessionAttempts::grantResume($session, $attempt, $at->addMinutes($minute));
    }

    GameSessionAttempts::grantResume($session, 'a', $at->addMinutes(10));
    GameSessionAttempts::grantResume($session, 'f', $at->addMinutes(11));

    expect(array_keys(GameSessionAttempts::granted($session, $at->addMinutes(12))))->toBe(['c', 'd', 'e', 'a', 'f']);
});

it('tells a member about a campaign once, though the device it went to was replaced since', function () {
    pushReady();
    $member = User::factory()->create();
    $first = guestPushDevice('membersfirstbrowser000000000000000000001', ['user_id' => $member->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1);

    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $first->forceFill(['gone_at' => now()])->save();
    guestPushDevice('membersnewbrowser00000000000000000000001', ['user_id' => $member->id, 'last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 18:30'))->toBe(0);
});

it('drops a queued new-duel push once the guest it was for signed in, and the version no longer gets members', function () {
    pushReady();
    Http::fake();
    $version = versionWithNewRival();
    $device = guestPushDevice('signsinbeforeitgoes000000000000000000001');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    $device->forceFill(['user_id' => User::factory()->create()->id])->save();
    app(ApplyGameTrafficAction::class)->handle($this->draft['admin'], $this->draft['game']->fresh(), GameAudience::Authenticated, [$this->version->id => 100]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->person_key)->toStartWith('b:')
        ->and($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('drops a queued rematch once the guest it was for signed in and started the game again under their account', function () {
    pushReady();
    Http::fake();
    $lost = loseDuelAt('2026-12-11 15:00');
    $device = guestPushDevice(DUEL_PUSH_BROWSER);
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    $member = User::factory()->create();
    $device->forceFill(['user_id' => $member->id])->save();
    GameAttempt::factory()->create(['game_id' => $lost->game_id, 'version_id' => $lost->version_id, 'user_id' => $member->id, 'visitor_hash' => null]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('drops a queued rematch once its game is no longer live', function () {
    pushReady();
    Http::fake();
    loseDuelAt('2026-12-11 15:00');
    guestPushDevice(DUEL_PUSH_BROWSER);
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    $this->draft['game']->forceFill(['status' => GameStatus::Archived])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('keeps a newer version\'s campaign when an older version, back in traffic, is told about from a page left open', function () {
    pushReady();
    $second = versionWithNewRival();
    $omar = User::factory()->persona()->create(['username' => 'omar']);
    $omarSet = duelSetAnsweredBy($this->draft, 'Duel O', $omar, 2);
    $this->step->forceFill(['settings' => [...$this->step->settings, 'rungs' => $this->step->settings['rungs'].','.$omar->id.':'.$omarSet->id]])->save();
    $third = playableVersion($this->draft, frozenDuelVersion($this->draft, 3));
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $running = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $third, PushAudience::Everyone, CarbonImmutable::now());

    foreach (GameAudience::cases() as $audience) {
        app(ApplyGameTrafficAction::class)->handle($this->draft['admin'], $this->draft['game']->fresh(), $audience, [$second->id => 100]);
    }

    expect(fn () => app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $second, PushAudience::Everyone, CarbonImmutable::now()))
        ->toThrow(ValidationException::class, 'A newer version’s campaign is running');

    expect(PushCampaign::query()->sole()->is($running))->toBeTrue()
        ->and($running->fresh()->ends_at->equalTo($running->ends_at))->toBeTrue();
});

it('lets nobody who may not manage notifications tell players, nor end the campaign running', function () {
    pushReady();
    $second = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $running = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $second, PushAudience::Everyone, CarbonImmutable::now());
    $omar = User::factory()->persona()->create(['username' => 'omar']);
    $omarSet = duelSetAnsweredBy($this->draft, 'Duel O', $omar, 2);
    $this->step->forceFill(['settings' => [...$this->step->settings, 'rungs' => $this->step->settings['rungs'].','.$omar->id.':'.$omarSet->id]])->save();
    $third = playableVersion($this->draft, frozenDuelVersion($this->draft, 3));
    $admin = $this->draft['admin'];
    // Their row as it is now, though the page still holds them as they were.
    User::query()->whereKey($admin->id)->update(['role' => UserRole::User->value]);

    expect(fn () => app(TellPlayersAboutDuelAction::class)->handle(User::factory()->create(), $third, PushAudience::Everyone, CarbonImmutable::now()))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(TellPlayersAboutDuelAction::class)->handle($admin, $third, PushAudience::Everyone, CarbonImmutable::now()))
        ->toThrow(AuthorizationException::class);

    expect(PushCampaign::query()->sole()->is($running))->toBeTrue()
        ->and($running->fresh()->ends_at->equalTo($running->ends_at))->toBeTrue();
});

it('tells a member about a campaign once, though they were told as a guest on a device removed since', function () {
    pushReady();
    $member = User::factory()->create();
    $first = guestPushDevice('toldasguestbrowser0000000000000000000001');
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->person_key)->toStartWith('b:');

    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $first->forceFill(['user_id' => $member->id, 'gone_at' => now()])->save();
    guestPushDevice('membersnextbrowser0000000000000000000001', ['user_id' => $member->id, 'last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 18:30'))->toBe(0);
});

it('drops a queued new-duel push once its member signed out and played the version as a guest on that device', function () {
    pushReady();
    Http::fake();
    $member = User::factory()->create();
    $device = guestPushDevice('signsoutandplays000000000000000000000001', ['user_id' => $member->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());
    planDailyPushesAt('2026-12-12 18:20');
    $push = PushDelivery::query()->sole();
    $device->forceFill(['user_id' => null])->save();
    GameAttempt::factory()->create(['game_id' => $this->draft['game']->id, 'version_id' => $version->id, 'user_id' => null, 'visitor_hash' => $device->visitor_hash]);
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->person_key)->toBe('u:'.$member->id)
        ->and($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('drops a queued new-duel push once its guest signed in as a member told about the campaign an evening before', function () {
    pushReady();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
    $member = User::factory()->create();
    guestPushDevice('memberstoldbrowser0000000000000000000001', ['user_id' => $member->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    $campaign = app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());
    planDailyPushesAt('2026-12-12 18:30');
    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $guest = guestPushDevice('guestsignsinlater00000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 18:20'))->toBe(1);

    $push = PushDelivery::query()->where('subscription_id', $guest->id)->sole();
    $guest->forceFill(['user_id' => $member->id])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-13 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->subject)->toBe($campaign->subject())
        ->and($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
});

it('tells a browser about a campaign once, though it was told while a member was signed in there and its subscription was replaced since', function () {
    pushReady();
    $member = User::factory()->create();
    $first = guestPushDevice('signedoutbrowser000000000000000000000001', ['user_id' => $member->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->person_key)->toBe('u:'.$member->id);

    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $first->forceFill(['user_id' => null, 'gone_at' => now()])->save();
    guestPushDevice('signedoutbrowser000000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 18:30'))->toBe(0);
});

it('still sends a campaign\'s push to a member\'s other device once one of them got it that evening', function () {
    pushReady();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
    $member = User::factory()->create();
    guestPushDevice('membersphonebrowser000000000000000000001', ['user_id' => $member->id]);
    guestPushDevice('memberslaptopbrowser00000000000000000001', ['user_id' => $member->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(2);

    // One went at the hour; the other was turned away once and is tried again a quarter of an hour later.
    PushDelivery::query()->orderBy('id')->first()->forceFill(['status' => PushDeliveryStatus::Sent])->save();
    PushDelivery::query()->orderByDesc('id')->first()->forceFill(['attempts' => 1, 'due_at' => CarbonImmutable::parse('2026-12-12 19:15', 'UTC')])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:15', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->orderBy('id')->pluck('status')->all())->toBe([PushDeliveryStatus::Sent, PushDeliveryStatus::Sent]);
});

it('drops a queued new-duel push once its guest, evenings in another time zone, signed in as a member told about the campaign hours before', function () {
    pushReady();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
    $member = User::factory()->create();
    guestPushDevice('memberinlosangeles0000000000000000000001', ['user_id' => $member->id, 'timezone' => 'America/Los_Angeles']);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    // 19:00 in Los Angeles is 03:00 UTC; 19:00 in Tokyo, seven hours later, is 10:00 UTC.
    expect(planDailyPushesAt('2026-12-13 02:30'))->toBe(1);

    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $guest = guestPushDevice('guestintokyo0000000000000000000000000001', ['timezone' => 'Asia/Tokyo', 'last_seen_at' => CarbonImmutable::parse('2026-12-13 02:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 09:30'))->toBe(1);

    $push = PushDelivery::query()->where('subscription_id', $guest->id)->sole();
    $guest->forceFill(['user_id' => $member->id])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect($push->fresh()->status)->toBe(PushDeliveryStatus::Cancelled);
});

it('tells a member about a campaign though another member was told in the browser they share', function () {
    pushReady();
    $before = User::factory()->create();
    $shared = guestPushDevice('familycomputerbrowser0000000000000000001', ['user_id' => $before->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());

    expect(planDailyPushesAt('2026-12-12 18:30'))->toBe(1);

    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $shared->forceFill(['gone_at' => now()])->save();
    $next = User::factory()->create();
    guestPushDevice('familycomputerbrowser0000000000000000001', ['user_id' => $next->id, 'last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 18:30'))->toBe(1)
        ->and(PushDelivery::query()->latest('id')->first()->person_key)->toBe('u:'.$next->id);
});

it('tells a member about a campaign though a guest planned with them in the browser they share was told there', function () {
    pushReady();
    $before = User::factory()->create();
    $shared = guestPushDevice('familycomputerbrowser0000000000000000001', ['user_id' => $before->id]);
    $version = versionWithNewRival();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'UTC'));
    app(TellPlayersAboutDuelAction::class)->handle($this->draft['admin'], $version, PushAudience::Everyone, CarbonImmutable::now());
    planDailyPushesAt('2026-12-12 18:30');
    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent->value]);
    $shared->forceFill(['gone_at' => now()])->save();
    $next = User::factory()->create();
    guestPushDevice('familycomputerbrowser0000000000000000001', ['user_id' => $next->id, 'last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);
    // A guest's subscription in that browser too, planned in the same batch: the browser it stands for was told.
    guestPushDevice('familycomputerbrowser0000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-13 10:00', 'UTC')]);

    expect(planDailyPushesAt('2026-12-13 18:30'))->toBe(1)
        ->and(PushDelivery::query()->latest('id')->first()->person_key)->toBe('u:'.$next->id);
});
