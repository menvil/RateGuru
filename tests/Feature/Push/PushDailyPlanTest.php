<?php

use App\Actions\Push\PlanDailyPushesAction;
use App\Actions\Push\SendQueuedPushesAction;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Enums\UserStatus;
use App\Models\Post;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/*
 * The daily push (docs/architecture/push.md, "The daily push"): at 19:00 in
 * each person's own time, one a day for a person across all their devices,
 * the first kind due for them, to each device that still wants it — and
 * checked again when it comes up.
 */

beforeEach(function () {
    bindFakeHostResolver(['fcm.googleapis.com' => ['142.250.74.42']]);
    Http::preventStrayRequests();
});

function planAt(string $utc): int
{
    test()->travelTo(CarbonImmutable::parse($utc, 'UTC'));

    return app(PlanDailyPushesAction::class)->handle(CarbonImmutable::now());
}

function guestDevice(string $browser, array $attributes = []): PushSubscription
{
    return PushSubscription::factory()->create(['visitor_hash' => browserHashOf($browser), 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-12 10:00', 'UTC'), ...$attributes]);
}

it('tells a guest about their waiting votes at 19:00 their time, in their language, once that day', function () {
    turnGuestVotesOn();
    pushReady();
    $device = guestDevice('GuestDailyToken0000000000000000000000001', ['locale' => 'ru', 'timezone' => 'Europe/Berlin']);
    makeWaitingVote('b:'.$device->visitor_hash, Post::factory()->published()->create(), ['created_at' => CarbonImmutable::parse('2026-12-10 12:00', 'UTC')]);

    expect(planAt('2026-12-12 16:30'))->toBe(0)
        ->and(planAt('2026-12-12 17:10'))->toBe(1);

    $push = PushDelivery::query()->sole();

    expect($push->kind)->toBe(PushKind::VotesWaiting)
        ->and($push->title)->toBe(config('push_messages.votes_waiting.title.ru'))
        ->and($push->person_key)->toBe('b:'.$device->visitor_hash)
        ->and($push->local_day)->toBe('2026-12-12')
        ->and($push->due_at->format('Y-m-d H:i'))->toBe('2026-12-12 18:00');

    expect(planAt('2026-12-12 18:30'))->toBe(0);
});

it('sends a member one push a day across all their devices, and never two within 18 hours', function () {
    pushReady();
    $member = User::factory()->create();
    PushSubscription::factory()->count(2)->create(['user_id' => $member->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-08 10:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(2)
        ->and(PushDelivery::query()->distinct()->pluck('kind')->map->value->all())->toBe(['come_back'])
        ->and(planAt('2026-12-12 20:00'))->toBe(0);

    // Moved east overnight: the next day's slot opens 15 hours after the last push.
    PushSubscription::query()->update(['timezone' => 'Asia/Tokyo']);

    expect(planAt('2026-12-13 09:30'))->toBe(0);
});

it('asks someone away to come back at 3 days and once more at 7, and drops it if they came back before it went', function () {
    pushReady();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
    $device = guestDevice('GuestComeBackToken0000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-09 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(1)
        ->and(planAt('2026-12-14 18:30'))->toBe(0)
        ->and(planAt('2026-12-16 18:30'))->toBe(1)
        ->and(planAt('2026-12-20 18:30'))->toBe(0);

    PushDelivery::query()->delete();
    $device->forceFill(['last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')])->save();
    planAt('2026-12-21 18:30');
    $device->forceFill(['last_seen_at' => CarbonImmutable::parse('2026-12-21 18:45', 'UTC')])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-21 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('skips a device that turned the kind off, rests, or left five in a row unopened, and moves to the next kind', function () {
    pushReady();
    PushMessage::query()->where('kind', 'top_of_day')->update(['enabled' => true]);
    $device = guestDevice('GuestChoicesToken00000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC'), 'kinds_off' => ['come_back']]);

    expect(planAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->kind)->toBe(PushKind::TopOfDay);

    PushDelivery::query()->delete();
    $device->forceFill(['kinds_off' => null, 'paused_until' => CarbonImmutable::parse('2026-12-20', 'UTC')])->save();

    expect(planAt('2026-12-12 18:40'))->toBe(0);

    $device->forceFill(['paused_until' => null, 'unopened_in_row' => 5])->save();

    expect(planAt('2026-12-12 18:50'))->toBe(0);
});

it('plans nothing while web push is off, and only administrators\' devices in the Test mode', function () {
    $guest = guestDevice('GuestModeToken00000000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(0);

    pushReady(PushMode::Test);
    $admin = User::factory()->admin()->create();
    PushSubscription::factory()->create(['user_id' => $admin->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:40'))->toBe(1)
        ->and(PushDelivery::query()->sole()->person_key)->toBe('u:'.$admin->id)
        ->and(PushDelivery::query()->where('subscription_id', $guest->id)->exists())->toBeFalse();
});

it('cancels a queued push whose kind its person turned off before it went', function () {
    pushReady();
    Http::fake();
    $device = guestDevice('GuestLateChoiceToken0000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')]);
    planAt('2026-12-12 18:30');
    $device->forceFill(['kinds_off' => ['come_back']])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});

it('says nothing about votes on posts nobody can see', function () {
    turnGuestVotesOn();
    pushReady();
    $device = guestDevice('GuestHiddenVotesToken000000000000000001');
    makeWaitingVote('b:'.$device->visitor_hash, Post::factory()->hidden()->create(), ['created_at' => CarbonImmutable::parse('2026-12-10 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(0);
});

it('keeps a device\'s history when it moves from a guest to an account', function () {
    pushReady();
    PushMessage::query()->where('kind', 'top_of_day')->update(['enabled' => true]);
    $device = guestDevice('GuestSignsInToken000000000000000000000001');

    expect(planAt('2026-12-12 18:30'))->toBe(1);

    $device->forceFill(['user_id' => User::factory()->create()->id])->save();

    expect(planAt('2026-12-12 18:40'))->toBe(0)
        ->and(PushDelivery::query()->count())->toBe(1);
});

it('does not count a push that reached nobody', function () {
    pushReady();
    $device = guestDevice('GuestCancelledToken0000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-09 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(1);

    PushDelivery::query()->update(['status' => PushDeliveryStatus::Cancelled]);

    expect(planAt('2026-12-13 18:30'))->toBe(1)
        ->and(PushDelivery::query()->latest('id')->first()->kind)->toBe(PushKind::ComeBack);
});

it('reads a member\'s last visit from their account as well as their devices', function () {
    pushReady();
    $member = User::factory()->create(['last_seen_at' => CarbonImmutable::parse('2026-12-12 17:00', 'UTC')]);
    PushSubscription::factory()->create(['user_id' => $member->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-01 10:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(0);
});

it('drops "come back" on every device once its person came back on any of them', function () {
    pushReady();
    Http::fake();
    $member = User::factory()->create();
    [$phone, $laptop] = PushSubscription::factory()->count(2)->create(['user_id' => $member->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-01 10:00', 'UTC')])->all();
    planAt('2026-12-12 18:30');
    $phone->forceFill(['last_seen_at' => CarbonImmutable::parse('2026-12-12 18:45', 'UTC')])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->pluck('status')->unique()->values()->all())->toBe([PushDeliveryStatus::Cancelled]);
    Http::assertNothingSent();
});

it('queues one push a device a day whatever runs overlap, and lets a late one expire with the evening', function () {
    pushReady();
    $device = guestDevice('GuestLateRunToken0000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-01 10:00', 'UTC')]);
    PushDelivery::query()->forceCreate(['subscription_id' => $device->id, 'local_day' => '2026-12-12', 'kind' => PushKind::ComeBack, 'title' => 't', 'body' => 'b', 'url' => '/', 'locale' => 'en', 'status' => PushDeliveryStatus::Cancelled, 'due_at' => CarbonImmutable::parse('2026-12-12 19:00', 'UTC'), 'expires_at' => CarbonImmutable::parse('2026-12-12 23:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(0)
        ->and(PushDelivery::query()->count())->toBe(1);

    PushDelivery::query()->delete();

    expect(planAt('2026-12-12 20:50'))->toBe(1)
        ->and(PushDelivery::query()->sole()->due_at->format('H:i'))->toBe('20:50')
        ->and(PushDelivery::query()->sole()->expires_at->format('H:i'))->toBe('23:00');
});

it('counts a device\'s unopened run again from zero once its person is back on the site', function () {
    pushReady();
    $device = guestDevice('GuestBackAgainToken0000000000000000000001', ['unopened_in_row' => 5]);

    $this->withCredentials()->postJson('/push/subscriptions/seen', ['endpoint' => $device->endpoint, 'auth' => $device->auth])->assertSuccessful();

    expect($device->fresh()->unopened_in_row)->toBe(0);
});

it('plans nothing for a member whose account is limited, banned or hidden', function () {
    pushReady();
    $away = ['timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-08 10:00', 'UTC')];

    foreach ([UserStatus::Limited, UserStatus::Banned, UserStatus::Shadowbanned] as $status) {
        PushSubscription::factory()->create(['user_id' => User::factory()->create(['status' => $status])->id, ...$away]);
    }

    $member = User::factory()->create();
    PushSubscription::factory()->create(['user_id' => $member->id, ...$away]);

    expect(planAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->person_key)->toBe('u:'.$member->id);
});

it('tells nobody about waiting votes while guest votes are switched off', function () {
    turnGuestVotesOn(['enabled' => false]);
    pushReady();
    $device = guestDevice('GuestVotesOffToken0000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-08 10:00', 'UTC')]);
    makeWaitingVote('b:'.$device->visitor_hash, Post::factory()->published()->create(), ['created_at' => CarbonImmutable::parse('2026-12-10 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(1)
        ->and(PushDelivery::query()->sole()->kind)->toBe(PushKind::ComeBack);
});

it('waits four evenings before the second come-back for someone already a week away at the first', function () {
    pushReady();
    guestDevice('GuestLongAwayToken0000000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-02 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(1)
        ->and(planAt('2026-12-13 18:30'))->toBe(0)
        ->and(planAt('2026-12-15 20:30'))->toBe(0)
        ->and(planAt('2026-12-16 18:05'))->toBe(1);
});

it('cancels a queued push whose kind an administrator switched off, or whose member was banned, before it went', function () {
    pushReady();
    Http::fake();
    $away = ['timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')];
    $member = User::factory()->create();
    PushSubscription::factory()->create(['user_id' => $member->id, ...$away]);
    $guest = guestDevice('GuestKindOffToken00000000000000000000001', $away);
    planAt('2026-12-12 18:30');
    $member->forceFill(['status' => UserStatus::Banned])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->where('person_key', 'u:'.$member->id)->sole()->status)->toBe(PushDeliveryStatus::Cancelled)
        ->and(PushDelivery::query()->where('subscription_id', $guest->id)->sole()->status)->not->toBe(PushDeliveryStatus::Cancelled);

    PushDelivery::query()->delete();
    planAt('2026-12-14 18:30');
    PushMessage::query()->where('kind', PushKind::ComeBack)->update(['enabled' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-12-14 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->where('subscription_id', $guest->id)->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
});

it('counts a come-back to a person\'s two devices as one evening, and still sends the second four evenings later', function () {
    pushReady();
    $member = User::factory()->create();
    PushSubscription::factory()->count(2)->create(['user_id' => $member->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-08 10:00', 'UTC')]);

    expect(planAt('2026-12-12 18:30'))->toBe(2);

    // One went at once, the other after a try-again moved its due time: still one evening.
    PushDelivery::query()->update(['status' => PushDeliveryStatus::Sent]);
    PushDelivery::query()->latest('id')->first()->forceFill(['due_at' => CarbonImmutable::parse('2026-12-12 19:05', 'UTC')])->save();

    expect(planAt('2026-12-15 18:30'))->toBe(0)
        ->and(planAt('2026-12-16 18:30'))->toBe(2);
});
