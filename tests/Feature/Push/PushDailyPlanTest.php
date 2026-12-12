<?php

use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\PlanDailyPushesAction;
use App\Actions\Push\SendQueuedPushesAction;
use App\Actions\Push\SetPushModeAction;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Models\Post;
use App\Models\PushDelivery;
use App\Models\PushMessage;
use App\Models\PushSetting;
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

function dailyPush(PushMode $mode = PushMode::On): void
{
    $admin = User::factory()->admin()->create();
    $settings = app(CreatePushKeysAction::class)->handle($admin, PushSetting::current()->lock_version);
    app(SetPushModeAction::class)->handle($admin, $mode, $settings->lock_version);
}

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
    dailyPush();
    $device = guestDevice('GuestDailyToken0000000000000000000000001', ['locale' => 'ru', 'timezone' => 'Europe/Berlin']);
    makeWaitingVote('b:'.$device->visitor_hash, Post::factory()->create(), ['created_at' => CarbonImmutable::parse('2026-12-10 12:00', 'UTC')]);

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
    dailyPush();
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
    dailyPush();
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
    dailyPush();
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

    dailyPush(PushMode::Test);
    $admin = User::factory()->admin()->create();
    PushSubscription::factory()->create(['user_id' => $admin->id, 'timezone' => 'UTC', 'last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')]);

    expect(planAt('2026-12-12 18:40'))->toBe(1)
        ->and(PushDelivery::query()->sole()->person_key)->toBe('u:'.$admin->id)
        ->and(PushDelivery::query()->where('subscription_id', $guest->id)->exists())->toBeFalse();
});

it('cancels a queued push whose kind its person turned off before it went', function () {
    dailyPush();
    Http::fake();
    $device = guestDevice('GuestLateChoiceToken0000000000000000001', ['last_seen_at' => CarbonImmutable::parse('2026-12-01 12:00', 'UTC')]);
    planAt('2026-12-12 18:30');
    $device->forceFill(['kinds_off' => ['come_back']])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 19:00', 'UTC'));

    app(SendQueuedPushesAction::class)->handle();

    expect(PushDelivery::query()->sole()->status)->toBe(PushDeliveryStatus::Cancelled);
    Http::assertNothingSent();
});
