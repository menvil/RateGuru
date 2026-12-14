<?php

use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\MarkPushOpenedAction;
use App\Actions\Push\SavePushSubscriptionAction;
use App\Actions\Push\SendQueuedPushesAction;
use App\Actions\Push\SetPushModeAction;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushGoneReason;
use App\Enums\PushMode;
use App\Exceptions\Push\CannotManagePushException;
use App\Exceptions\Push\PushSubscriptionRefusedException;
use App\Models\PushDelivery;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Import\Dns\HostResolver;
use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use App\Support\Push\PushServiceHosts;
use App\Support\Push\PushSubscriptionInput;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

/*
 * Web push's sending (docs/architecture/push.md): the keys and the mode, a
 * browser's subscription kept only with its own keys, the outbox sent to the
 * known push services alone — encrypted, signed, pinned — what each answer
 * means, and the receipts that say a push was shown and opened.
 */

beforeEach(function () {
    bindFakeHostResolver([
        'fcm.googleapis.com' => ['142.250.74.42'],
        'updates.push.services.mozilla.com' => ['34.117.1.1'],
        'intranet.notify.windows.com' => ['10.0.0.7'],
    ]);
    Http::preventStrayRequests();
});

/** The public key a browser subscribes with now, as the page hands it over. */
function pushKey(): string
{
    return (string) PushSetting::current()->vapid_public_key;
}

/** The fake resolver, counting its lookups. */
function countingHostResolver(): object
{
    $counted = new class(app(HostResolver::class)) implements HostResolver
    {
        public int $lookups = 0;

        public function __construct(private readonly HostResolver $inner) {}

        public function resolve(string $host): array
        {
            $this->lookups++;

            return $this->inner->resolve($host);
        }
    };
    app()->instance(HostResolver::class, $counted);

    return $counted;
}

function queuedPush(array $subscription = [], array $delivery = []): PushDelivery
{
    return PushDelivery::factory()->for(PushSubscription::factory()->create($subscription), 'subscription')->create($delivery);
}

it('sends a queued push encrypted, signed for its push service, pinned and in time, and marks it sent', function () {
    pushReady();
    $push = queuedPush();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

    $outcomes = app(SendQueuedPushesAction::class)->handle();

    expect($outcomes)->toBe([$push->id => PushDeliveryStatus::Sent])
        ->and($push->refresh()->status)->toBe(PushDeliveryStatus::Sent)
        ->and($push->sent_at)->not->toBeNull()
        ->and($push->http_status)->toBe(201)
        ->and($push->subscription->refresh()->last_sent_at)->not->toBeNull()
        // A test proves the device gets them; it is no unopened push.
        ->and($push->subscription->unopened_in_row)->toBe(0);

    Http::assertSent(function (Request $request) use ($push): bool {
        $settings = PushSetting::current();

        return $request->url() === $push->subscription->endpoint
            && $request->method() === 'POST'
            && $request->header('Content-Encoding')[0] === 'aes128gcm'
            && preg_match('/\A[1-9]\d*\z/', $request->header('TTL')[0]) === 1 && (int) $request->header('TTL')[0] <= 4 * 3600
            && $request->header('Topic')[0] === 'test'
            && str_starts_with($request->header('Authorization')[0], 'vapid t=')
            && str_ends_with($request->header('Authorization')[0], ', k='.$settings->vapid_public_key)
            // The salt, the record size 4096, the server key's length and the key itself, then the record.
            && substr($request->body(), 16, 4) === pack('N', 4096)
            && ord($request->body()[20]) === 65
            && ! str_contains($request->body(), 'Test notification');
    });
});

it('marks the subscription gone when its push service says it no longer exists', function (int $status) {
    pushReady();
    $push = queuedPush();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', $status)]);

    app(SendQueuedPushesAction::class)->handle();

    expect($push->refresh()->status)->toBe(PushDeliveryStatus::Gone)
        ->and($push->subscription->refresh()->gone_at)->not->toBeNull()
        ->and($push->subscription->gone_reason)->toBe(PushGoneReason::Service);
})->with([404, 410]);

it('tries a push again, and keeps the subscription, when its old address went because the browser renewed it meanwhile', function () {
    pushReady();
    $push = queuedPush();
    Http::fake(['https://fcm.googleapis.com/*' => function () use ($push) {
        // The worker's renewal lands while the push is on its way to the old address.
        PushSubscription::query()->whereKey($push->subscription_id)->update(['endpoint' => 'https://fcm.googleapis.com/fcm/send/renewed-meanwhile', 'endpoint_hash' => PushSubscription::hashOf('https://fcm.googleapis.com/fcm/send/renewed-meanwhile')]);

        return Http::response('', 410);
    }]);

    app(SendQueuedPushesAction::class)->handle();

    expect($push->refresh()->status)->toBe(PushDeliveryStatus::Pending)
        ->and($push->subscription->refresh()->gone_at)->toBeNull();
});

it('writes down as sent a push a renewal ended while it was out once its push service took it, and leaves one it did not take ended', function (int $answer, PushDeliveryStatus $status) {
    pushReady();
    $push = queuedPush(delivery: ['local_day' => '2026-12-14']);
    Http::fake(['https://fcm.googleapis.com/*' => function () use ($push, $answer) {
        // A renewal gives the device's day to a push already sent at the new address, and ends this one.
        PushDelivery::query()->whereKey($push->id)->update(['local_day' => null, 'status' => PushDeliveryStatus::Gone]);

        return Http::response('', $answer);
    }]);

    app(SendQueuedPushesAction::class)->handle();

    expect($push->refresh()->only(['local_day', 'status', 'attempts']))->toBe(['local_day' => null, 'status' => $status, 'attempts' => 1])
        ->and($push->sent_at !== null)->toBe($status === PushDeliveryStatus::Sent)
        ->and($push->subscription->refresh()->last_sent_at !== null)->toBe($status === PushDeliveryStatus::Sent)
        ->and($push->subscription->gone_at)->toBeNull();
})->with([
    'taken' => [201, PushDeliveryStatus::Sent],
    'to be tried again' => [503, PushDeliveryStatus::Gone],
    'refused' => [400, PushDeliveryStatus::Gone],
]);

it('tries again when the service asks, as long as it asks for, then gives up after four tries', function () {
    pushReady();
    $push = queuedPush(delivery: ['expires_at' => now()->addHours(4)]);
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 429, ['Retry-After' => '600'])]);

    app(SendQueuedPushesAction::class)->handle();

    expect($push->refresh()->status)->toBe(PushDeliveryStatus::Pending)
        ->and($push->attempts)->toBe(1)
        ->and((int) round(now()->diffInSeconds($push->due_at)))->toBeGreaterThanOrEqual(595);

    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 503)]);

    foreach (range(2, 4) as $try) {
        PushDelivery::query()->whereKey($push->id)->update(['due_at' => now()]);
        app(SendQueuedPushesAction::class)->handle();
    }

    expect($push->refresh()->status)->toBe(PushDeliveryStatus::Failed)
        ->and($push->attempts)->toBe(4);
});

it('drops a push that would come too late rather than send it late', function () {
    pushReady();
    $outOfTime = queuedPush(delivery: ['due_at' => now()->subHours(5), 'expires_at' => now()->subHour()]);
    $retryTooLate = queuedPush(delivery: ['expires_at' => now()->addSeconds(30)]);
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 500)]);

    app(SendQueuedPushesAction::class)->handle();

    expect($outOfTime->refresh()->status)->toBe(PushDeliveryStatus::Expired)
        ->and($retryTooLate->refresh()->status)->toBe(PushDeliveryStatus::Expired);

    Http::assertSentCount(1);
});

it('never sends to an address that is not a known push service, or not a public host', function () {
    pushReady();
    $elsewhere = queuedPush(['endpoint' => 'https://example.com/push/abc', 'endpoint_hash' => PushSubscription::hashOf('https://example.com/push/abc')]);
    $private = queuedPush(['endpoint' => 'https://intranet.notify.windows.com/w/?token=x', 'endpoint_hash' => PushSubscription::hashOf('https://intranet.notify.windows.com/w/?token=x')]);
    Http::fake();

    app(SendQueuedPushesAction::class)->handle();

    expect($elsewhere->refresh()->status)->toBe(PushDeliveryStatus::Failed)
        ->and($private->refresh()->status)->toBe(PushDeliveryStatus::Failed);

    Http::assertNothingSent();
});

it('sends nothing while web push is off, or before there are keys', function () {
    $push = queuedPush();
    Http::fake();

    expect(app(SendQueuedPushesAction::class)->handle())->toBeNull();

    $this->artisan('push:send')->assertSuccessful();

    expect($push->refresh()->status)->toBe(PushDeliveryStatus::Pending);
    Http::assertNothingSent();
});

it('takes up a claim that died with its process, and leaves a fresh one alone', function () {
    pushReady();
    $stale = queuedPush(delivery: ['status' => PushDeliveryStatus::Sending, 'attempts' => 1, 'claimed_at' => now()->subMinutes(3)]);
    $fresh = queuedPush(delivery: ['status' => PushDeliveryStatus::Sending, 'attempts' => 1, 'claimed_at' => now()->subSeconds(10)]);
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

    $this->artisan('push:send')->assertSuccessful();

    expect($stale->refresh()->status)->toBe(PushDeliveryStatus::Sent)
        ->and($stale->attempts)->toBe(2)
        ->and($fresh->refresh()->status)->toBe(PushDeliveryStatus::Sending);
});

it('counts a push shown once, at its signed address, without a session or a visit', function () {
    $push = queuedPush(delivery: ['status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    $address = URL::temporarySignedRoute('push.receipts.shown', now()->addHour(), ['delivery' => $push->id], absolute: false);

    $this->post('/push/receipts/'.$push->id.'/shown')->assertForbidden();

    $response = $this->post($address)->assertNoContent();

    expect($response->headers->getCookies())->toBe([])
        ->and($push->refresh()->shown_at)->not->toBeNull();

    $shown = $push->shown_at;
    $this->travel(5)->minutes();
    $this->post($address)->assertNoContent();

    expect($push->refresh()->shown_at->equalTo($shown))->toBeTrue();
});

it('counts a push opened, remembers it in the session, and leads on only to a page of the site', function () {
    $push = queuedPush(['unopened_in_row' => 3], ['status' => PushDeliveryStatus::Sent, 'url' => '/games/trust-your-taste']);
    $address = URL::temporarySignedRoute('push.open', now()->addDays(30), ['delivery' => $push->id], absolute: false);

    $this->get('/push/open/'.$push->id)->assertForbidden();

    $this->get($address)->assertRedirect('/games/trust-your-taste')->assertSessionHas('push.opened.delivery', $push->id);

    expect($push->refresh()->opened_at)->not->toBeNull()
        ->and($push->shown_at)->not->toBeNull()
        ->and($push->subscription->refresh()->unopened_in_row)->toBe(0);

    foreach (['//evil.example/x', '/\\evil.example', 'https://evil.example/', 'javascript:alert(1)'] as $elsewhere) {
        $other = queuedPush(delivery: ['status' => PushDeliveryStatus::Sent, 'url' => $elsewhere]);

        $this->get(URL::temporarySignedRoute('push.open', now()->addDay(), ['delivery' => $other->id], absolute: false))->assertRedirect('/');
    }
});

it('keeps a subscription only with its own keys, refreshed when the same browser comes again', function () {
    pushReady();
    $admin = User::factory()->admin()->create();
    $browser = P256::generate();
    $sent = [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc:'.str_repeat('x', 100),
        'keys' => ['p256dh' => Base64Url::encode($browser['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))],
    ];
    $input = PushSubscriptionInput::read($sent, 'Asia/Calcutta', app(PushServiceHosts::class), 'UTC');
    $ua = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

    $first = app(SavePushSubscriptionAction::class)->handle($admin, $input, 'en', $ua, false, pushKey());
    $again = app(SavePushSubscriptionAction::class)->handle($admin, [...$input, 'timezone' => 'Europe/Kiev'], 'ru', $ua, true, pushKey());

    expect($again->id)->toBe($first->id)
        ->and($again->timezone)->toBe('Europe/Kiev')
        ->and($again->locale)->toBe('ru')
        ->and($again->installed_app)->toBeTrue()
        ->and($again->platform->value)->toBe('android')
        ->and($again->browser->value)->toBe('chrome')
        ->and(PushSubscription::query()->count())->toBe(1)
        ->and($again->getRawOriginal('endpoint'))->not->toContain('fcm.googleapis.com');

    $someoneElse = User::factory()->admin()->create();

    expect(fn () => app(SavePushSubscriptionAction::class)->handle($someoneElse, [...$input, 'auth' => Base64Url::encode(random_bytes(16))], 'en', $ua, false, pushKey()))
        ->toThrow(PushSubscriptionRefusedException::class)
        ->and($first->refresh()->user_id)->toBe($admin->id);
});

it('reads only a usable subscription from what a browser sends', function (mixed $sent, bool $usable) {
    expect(PushSubscriptionInput::read($sent, 'Nowhere/Land', app(PushServiceHosts::class), 'UTC') !== null)->toBe($usable);
})->with(function () {
    $key = Base64Url::encode(P256::generate()['public_raw']);
    $auth = Base64Url::encode(random_bytes(16));
    $at = fn (string $endpoint, ?string $p256dh = null, ?string $secret = null): array => ['endpoint' => $endpoint, 'keys' => ['p256dh' => $p256dh ?? $key, 'auth' => $secret ?? $auth]];

    return [
        'Google' => [$at('https://fcm.googleapis.com/fcm/send/abc'), true],
        'Mozilla' => [$at('https://updates.push.services.mozilla.com/wpush/v2/abc'), true],
        'Apple' => [$at('https://web.push.apple.com/QK1z'), true],
        'Microsoft' => [$at('https://wns2-par02p.notify.windows.com/w/?token=abc'), true],
        'the host in capitals' => [$at('HTTPS://FCM.googleapis.com/fcm/send/abc'), true],
        'the default port spelt out' => [$at('https://fcm.googleapis.com:443/fcm/send/abc'), true],
        'another host' => [$at('https://example.com/fcm/send/abc'), false],
        'a trailing dot' => [$at('https://fcm.googleapis.com./fcm/send/abc'), false],
        'an IPv6 address' => [$at('https://[2a00:1450:4001::200a]/fcm/send/abc'), false],
        'a punycode lookalike' => [$at('https://xn--fcm-googleapis-0ub.com/fcm/send/abc'), false],
        'a lookalike' => [$at('https://fcm.googleapis.com.evil.example/abc'), false],
        'the suffix alone' => [$at('https://notify.windows.com/w/'), false],
        'plain http' => [$at('http://fcm.googleapis.com/fcm/send/abc'), false],
        'another port' => [$at('https://fcm.googleapis.com:8443/fcm/send/abc'), false],
        'a user name' => [$at('https://user@fcm.googleapis.com/fcm/send/abc'), false],
        'a key off the curve' => [$at('https://fcm.googleapis.com/fcm/send/abc', Base64Url::encode("\x04".str_repeat("\x01", 64))), false],
        'a short auth secret' => [$at('https://fcm.googleapis.com/fcm/send/abc', null, Base64Url::encode(random_bytes(8))), false],
        'no keys' => [['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'], false],
        'not an object' => ['https://fcm.googleapis.com/fcm/send/abc', false],
    ];
});

it('takes the browser\'s time zone when PHP knows it, old names included, and the default otherwise', function () {
    expect(PushSubscriptionInput::timezone('Asia/Calcutta', 'UTC'))->toBe('Asia/Calcutta')
        ->and(PushSubscriptionInput::timezone('Pacific/Chatham', 'UTC'))->toBe('Pacific/Chatham')
        ->and(PushSubscriptionInput::timezone('Etc/Unknown', 'UTC'))->toBe('UTC')
        ->and(PushSubscriptionInput::timezone('+05:30', 'UTC'))->toBe('UTC')
        ->and(PushSubscriptionInput::timezone(null, 'UTC'))->toBe('UTC');
});

it('keeps no subscription while web push is off, and only administrators\' in the Test mode', function () {
    $input = PushSubscriptionInput::read([
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
        'keys' => ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))],
    ], 'UTC', app(PushServiceHosts::class), 'UTC');

    expect(fn () => app(SavePushSubscriptionAction::class)->handle(User::factory()->admin()->create(), $input, 'en', '', false, pushKey()))->toThrow(PushSubscriptionRefusedException::class);

    pushReady(PushMode::Test);

    expect(fn () => app(SavePushSubscriptionAction::class)->handle(User::factory()->create(), $input, 'en', '', false, pushKey()))->toThrow(PushSubscriptionRefusedException::class)
        ->and(fn () => app(SavePushSubscriptionAction::class)->handle(null, $input, 'en', '', false, pushKey()))->toThrow(PushSubscriptionRefusedException::class)
        ->and(app(SavePushSubscriptionAction::class)->handle(User::factory()->admin()->create(), $input, 'en', '', false, pushKey())->exists)->toBeTrue();
});

it('keeps ten active subscriptions an account at most, retiring the one seen longest ago', function () {
    pushReady();
    $admin = User::factory()->admin()->create();
    $kept = PushSubscription::factory()->count(10)->sequence(fn ($sequence) => ['last_seen_at' => now()->subDays(20 - $sequence->index)])->create(['user_id' => $admin->id]);
    $input = PushSubscriptionInput::read([
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/eleventh',
        'keys' => ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))],
    ], 'UTC', app(PushServiceHosts::class), 'UTC');

    app(SavePushSubscriptionAction::class)->handle($admin, $input, 'en', '', false, pushKey());

    expect(PushSubscription::query()->active()->where('user_id', $admin->id)->count())->toBe(10)
        ->and($kept->first()->refresh()->gone_reason)->toBe(PushGoneReason::Replaced)
        ->and($kept->last()->refresh()->gone_at)->toBeNull();
});

it('makes the keys once, never again while browsers are subscribed, and needs them for any mode but off', function () {
    $admin = User::factory()->admin()->create();

    expect(fn () => app(SetPushModeAction::class)->handle($admin, PushMode::Test, PushSetting::current()->lock_version))->toThrow(CannotManagePushException::class);

    $settings = app(CreatePushKeysAction::class)->handle($admin, PushSetting::current()->lock_version);
    $public = Base64Url::decode((string) $settings->vapid_public_key);

    expect(P256::isPublicKey((string) $public))->toBeTrue()
        ->and(P256::rawPublicKey(P256::privateKey((string) $settings->refresh()->vapid_private_key)))->toBe($public)
        ->and($settings->getRawOriginal('vapid_private_key'))->not->toContain('PRIVATE KEY')
        ->and($settings->toArray())->not->toHaveKey('vapid_private_key');

    PushSubscription::factory()->create();

    expect(fn () => app(CreatePushKeysAction::class)->handle($admin, $settings->lock_version))->toThrow(CannotManagePushException::class)
        // A change saved meanwhile is never overwritten.
        ->and(fn () => app(SetPushModeAction::class)->handle($admin, PushMode::On, $settings->lock_version - 1))->toThrow(CannotManagePushException::class)
        ->and(fn () => app(SetPushModeAction::class)->handle(User::factory()->create(), PushMode::On, $settings->lock_version))->toThrow(CannotManagePushException::class);
});

it('tries again when a push service\'s name could not be looked up, rather than giving the push up, and looks it up once for the run', function () {
    pushReady();
    $apple = ['endpoint' => 'https://web.push.apple.com/QK1z', 'endpoint_hash' => PushSubscription::hashOf('https://web.push.apple.com/QK1z'), 'platform' => 'ios', 'browser' => 'safari'];
    $push = queuedPush($apple);
    $another = queuedPush([...$apple, 'endpoint' => 'https://web.push.apple.com/QK2z', 'endpoint_hash' => PushSubscription::hashOf('https://web.push.apple.com/QK2z')]);
    $counted = countingHostResolver();
    Http::fake();

    app(SendQueuedPushesAction::class)->handle();

    expect($push->refresh()->status)->toBe(PushDeliveryStatus::Pending)
        ->and($push->attempts)->toBe(1)
        ->and($another->refresh()->status)->toBe(PushDeliveryStatus::Pending)
        ->and($counted->lookups)->toBe(1);

    Http::assertNothingSent();
});

it('looks a push service up once for a run and pins every push to it to the same address', function () {
    pushReady();
    queuedPush();
    queuedPush();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);
    $counted = countingHostResolver();

    $outcomes = app(SendQueuedPushesAction::class)->handle();

    expect(array_values(array_unique(array_map(fn ($status) => $status->value, $outcomes))))->toBe(['sent'])
        ->and($counted->lookups)->toBe(1);
});

it('sends nothing with a private key that can no longer be read, and lets new keys end every subscription made with the old', function () {
    pushReady();
    $push = queuedPush();
    PushSetting::query()->whereKey(1)->update(['vapid_private_key' => 'eyJpdiI6Im5vdCBvdXJzIn0=']);
    Http::fake();

    expect(app(SendQueuedPushesAction::class)->handle())->toBeNull()
        ->and($push->refresh()->status)->toBe(PushDeliveryStatus::Pending);

    app(CreatePushKeysAction::class)->handle(User::factory()->admin()->create(), PushSetting::current()->lock_version);

    expect(PushSetting::current()->readablePrivateKey())->not->toBeNull()
        ->and($push->subscription->refresh()->gone_reason)->toBe(PushGoneReason::KeysReplaced);

    Http::assertNothingSent();
});

it('still sends an administrator\'s test while web push is off, and cancels anything else', function () {
    pushReady(PushMode::Off);
    $test = queuedPush();
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

    $this->artisan('push:send')->assertSuccessful();

    expect($test->refresh()->status)->toBe(PushDeliveryStatus::Sent);
});

it('keeps an address in one spelling, so another spelling of the same device is still known by its own keys', function () {
    pushReady();
    $admin = User::factory()->admin()->create();
    $keys = ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))];
    $read = fn (string $endpoint, array $with): ?array => PushSubscriptionInput::read(['endpoint' => $endpoint, 'keys' => $with], 'UTC', app(PushServiceHosts::class), 'UTC');

    $kept = app(SavePushSubscriptionAction::class)->handle($admin, $read('https://fcm.googleapis.com/fcm/send/device', $keys), 'en', '', false, pushKey());

    expect($kept->endpoint)->toBe('https://fcm.googleapis.com/fcm/send/device')
        ->and($read('HTTPS://FCM.GOOGLEAPIS.COM:443/fcm/send/device', $keys)['endpoint'])->toBe('https://fcm.googleapis.com/fcm/send/device')
        ->and(fn () => app(SavePushSubscriptionAction::class)->handle(
            User::factory()->admin()->create(),
            $read('https://FCM.googleapis.com:443/fcm/send/device', ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))]),
            'en', '', false, pushKey(),
        ))->toThrow(PushSubscriptionRefusedException::class);
});

it('never shows a subscription\'s address or auth secret in its array form', function () {
    $subscription = PushSubscription::factory()->create();

    expect($subscription->toArray())->not->toHaveKeys(['endpoint', 'auth'])
        ->and(json_encode($subscription))->not->toContain('fcm.googleapis.com');
});

it('refuses a receipt or an open whose signature was tampered with or has run out', function () {
    $push = queuedPush(delivery: ['status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    $shown = URL::temporarySignedRoute('push.receipts.shown', now()->addHour(), ['delivery' => $push->id], absolute: false);
    $open = URL::temporarySignedRoute('push.open', now()->addHour(), ['delivery' => $push->id], absolute: false);
    $other = queuedPush(delivery: ['status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);

    $this->post(str_replace('/'.$push->id.'/', '/'.$other->id.'/', $shown))->assertForbidden();
    $this->get(str_replace('/'.$push->id.'?', '/'.$other->id.'?', $open))->assertForbidden();

    $this->travel(2)->hours();

    $this->post($shown)->assertForbidden();
    $this->get($open)->assertForbidden();

    expect($push->refresh()->shown_at)->toBeNull()->and($other->refresh()->opened_at)->toBeNull();
});

it('credits a session to a push only on its first open, so a link passed on credits nobody else', function () {
    $push = queuedPush(delivery: ['status' => PushDeliveryStatus::Sent, 'url' => '/']);
    $open = URL::temporarySignedRoute('push.open', now()->addDay(), ['delivery' => $push->id], absolute: false);

    $this->get($open)->assertSessionHas('push.opened.delivery', $push->id);

    $this->flushSession();

    $this->get($open)->assertRedirect('/')->assertSessionMissing('push.opened');
});

it('never brings back a subscription made with keys since replaced', function () {
    $settings = pushReady();
    $admin = User::factory()->admin()->create();
    $input = PushSubscriptionInput::read([
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/old-keys',
        'keys' => ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))],
    ], 'UTC', app(PushServiceHosts::class), 'UTC');
    $old = app(SavePushSubscriptionAction::class)->handle($admin, $input, 'en', '', false, pushKey());
    PushSetting::query()->whereKey(1)->update(['vapid_private_key' => 'eyJpdiI6Im5vdCBvdXJzIn0=']);

    expect(fn () => app(SavePushSubscriptionAction::class)->handle($admin, $input, 'en', '', false, pushKey()))->toThrow(PushSubscriptionRefusedException::class);

    app(CreatePushKeysAction::class)->handle($admin, $settings->lock_version);

    expect(fn () => app(SavePushSubscriptionAction::class)->handle($admin, $input, 'en', '', false, pushKey()))->toThrow(PushSubscriptionRefusedException::class)
        ->and($old->refresh()->gone_reason)->toBe(PushGoneReason::KeysReplaced);
});

it('refuses a subscription made with keys other than the site\'s own now, so a page opened before new keys asks for a reload', function () {
    pushReady();
    $input = PushSubscriptionInput::read([
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/stale-page',
        'keys' => ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))],
    ], 'UTC', app(PushServiceHosts::class), 'UTC');

    expect(fn () => app(SavePushSubscriptionAction::class)->handle(User::factory()->admin()->create(), $input, 'en', '', false, Base64Url::encode(P256::generate()['public_raw'])))
        ->toThrow(PushSubscriptionRefusedException::class, 'The keys changed after this page was opened. Reload it and subscribe again.')
        ->and(PushSubscription::query()->count())->toBe(0);
});

it('writes a push\'s answer to the row a renewal moved it to while the answer was on its way', function () {
    pushReady();
    $push = queuedPush();
    $renewed = PushSubscription::factory()->create();
    $answered = false;
    $moved = false;
    Http::fake(['https://fcm.googleapis.com/*' => function () use (&$answered) {
        $answered = true;

        return Http::response('', 201);
    }]);
    $commits = 0;
    $commitsAtLocks = [];
    Event::listen(TransactionCommitted::class, function () use (&$commits): void {
        $commits++;
    });
    // The renewal lands between the answer's read of the push and its locks.
    PushSubscription::retrieved(function () use (&$answered, &$moved, &$commits, &$commitsAtLocks, $push, $renewed): void {
        if (! $answered) {
            return;
        }

        $commitsAtLocks[] = $commits;

        if (! $moved) {
            $moved = true;
            PushDelivery::query()->whereKey($push->id)->update(['subscription_id' => $renewed->id]);
        }
    });

    app(SendQueuedPushesAction::class)->handle();

    // The first try ended in its own transaction before the second asked for the new row's lock.
    expect($commitsAtLocks[1] ?? null)->toBeGreaterThan($commitsAtLocks[0])
        ->and($moved)->toBeTrue()
        ->and($push->refresh()->status)->toBe(PushDeliveryStatus::Sent)
        ->and($push->subscription_id)->toBe($renewed->id)
        ->and($renewed->refresh()->last_sent_at)->not->toBeNull();
});

it('resets the unopened run of the row a renewal moved a waiting push to while it was opened', function () {
    pushReady();
    $push = queuedPush([], ['status' => PushDeliveryStatus::Sending]);
    $renewed = PushSubscription::factory()->create(['unopened_in_row' => 3]);
    $moved = false;
    PushSubscription::retrieved(function () use (&$moved, $push, $renewed): void {
        if (! $moved) {
            $moved = true;
            PushDelivery::query()->whereKey($push->id)->update(['subscription_id' => $renewed->id]);
        }
    });

    app(MarkPushOpenedAction::class)->handle($push->id);

    expect($moved)->toBeTrue()
        ->and($push->refresh()->opened_at)->not->toBeNull()
        ->and($renewed->refresh()->unopened_in_row)->toBe(0);
});

it('resets the unopened run of the device\'s row of now when a push sent to a row since replaced is opened', function () {
    pushReady();
    $renewed = PushSubscription::factory()->create(['unopened_in_row' => 4]);
    $push = queuedPush(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $renewed->id, 'unopened_in_row' => 2], ['status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);

    app(MarkPushOpenedAction::class)->handle($push->id);

    expect($renewed->refresh()->unopened_in_row)->toBe(0)
        ->and($push->refresh()->opened_at)->not->toBeNull();
});

it('follows renewals all the way to the device\'s row of now when a push to a long-replaced row opens, and never from a row in use', function () {
    pushReady();
    $now = PushSubscription::factory()->create(['unopened_in_row' => 4]);
    $between = PushSubscription::factory()->create(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $now->id, 'unopened_in_row' => 3]);
    $push = queuedPush(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $between->id, 'unopened_in_row' => 2], ['status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);

    app(MarkPushOpenedAction::class)->handle($push->id);

    expect($now->refresh()->unopened_in_row)->toBe(0)
        ->and($between->refresh()->unopened_in_row)->toBe(3);

    // A row in use is the device's own, whatever link a bug left on it.
    $inUse = queuedPush(['replaced_by_id' => $between->id, 'unopened_in_row' => 2], ['status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    $between->forceFill(['unopened_in_row' => 3])->save();

    app(MarkPushOpenedAction::class)->handle($inUse->id);

    expect($inUse->subscription->refresh()->unopened_in_row)->toBe(0)
        ->and($between->refresh()->unopened_in_row)->toBe(3);
});

it('still resets the device when its push kept moving through every try of the open', function () {
    pushReady();
    $push = queuedPush([], ['status' => PushDeliveryStatus::Sending, 'sent_at' => now()]);
    $rows = PushSubscription::factory()->count(3)->create(['unopened_in_row' => 2])->all();
    // The last row it moved to was itself replaced by a renewal since: the device is the fourth.
    $fourth = PushSubscription::factory()->create(['unopened_in_row' => 2]);
    $rows[2]->forceFill(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $fourth->id])->save();
    $moves = 0;
    PushSubscription::retrieved(function () use (&$moves, $push, $rows): void {
        if ($moves < 3) {
            PushDelivery::query()->whereKey($push->id)->update(['subscription_id' => $rows[$moves]->id]);
            $moves++;
        }
    });

    $opened = app(MarkPushOpenedAction::class)->handle($push->id);

    expect($opened['first'])->toBeTrue()
        ->and($push->refresh()->opened_at)->not->toBeNull()
        ->and($fourth->refresh()->unopened_in_row)->toBe(0)
        ->and($rows[2]->refresh()->unopened_in_row)->toBe(2);
});

it('follows a chain of renewals of any length to the device\'s row of now, without going round in a circle', function () {
    pushReady();
    $rows = PushSubscription::factory()->count(7)->create(['unopened_in_row' => 2])->all();

    foreach (array_slice($rows, 0, 6) as $index => $row) {
        $row->forceFill(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $rows[$index + 1]->id])->save();
    }

    $push = PushDelivery::factory()->create(['subscription_id' => $rows[0]->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    app(MarkPushOpenedAction::class)->handle($push->id);

    expect($rows[6]->refresh()->unopened_in_row)->toBe(0)
        ->and($rows[5]->refresh()->unopened_in_row)->toBe(2);

    // A circle a bug could leave behind ends where it closes, on the last row it reached.
    $rows[6]->forceFill(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $rows[5]->id, 'unopened_in_row' => 2])->save();
    $again = PushDelivery::factory()->create(['subscription_id' => $rows[5]->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);

    expect(app(MarkPushOpenedAction::class)->handle($again->id)['first'])->toBeTrue()
        ->and($rows[6]->refresh()->unopened_in_row)->toBe(0)
        ->and($rows[5]->refresh()->unopened_in_row)->toBe(2);
});

it('stays on a row in use, whatever link it carries', function () {
    pushReady();
    // Y is in use, with a link a bug left behind; X was replaced by Y.
    $z = PushSubscription::factory()->create(['unopened_in_row' => 5]);
    $y = PushSubscription::factory()->create(['unopened_in_row' => 2, 'replaced_by_id' => $z->id]);
    $x = PushSubscription::factory()->create(['gone_at' => now()->subHour(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $y->id]);
    $push = PushDelivery::factory()->create(['subscription_id' => $x->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()->subDays(3)]);

    app(MarkPushOpenedAction::class)->handle($push->id);

    expect($y->refresh()->unopened_in_row)->toBe(0)
        ->and($z->refresh()->unopened_in_row)->toBe(5);
});
