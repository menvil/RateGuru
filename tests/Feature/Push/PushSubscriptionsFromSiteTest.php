<?php

use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Push\CreatePushKeysAction;
use App\Actions\Push\LinkPushSubscriptionsToAccountAction;
use App\Actions\Push\MarkPushOpenedAction;
use App\Actions\Push\PurgePushRecordsAction;
use App\Actions\Push\SetPushChoicesAction;
use App\Enums\PushDeliveryStatus;
use App\Enums\PushGoneReason;
use App\Enums\PushKind;
use App\Enums\PushMode;
use App\Livewire\Push\NotificationSettingsPage;
use App\Models\PushDelivery;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * Subscribing from the site (docs/architecture/push.md, "Subscriptions"):
 * guests and members alike while web push is on, the browser kept with a
 * subscription only while it lets the site measure, what a browser says
 * about its own subscription heard only with its auth secret, subscriptions
 * following who is signed in, and the Notifications page where a person
 * chooses what this device gets.
 */

function subscribeFromSite(array $subscription, array $extra = []): TestResponse
{
    // A page's script sends the browser's cookies with it.
    return test()->withCredentials()->postJson('/push/subscriptions', [
        'subscription' => $subscription,
        'timezone' => 'Europe/Berlin',
        'standalone' => false,
        'key' => (string) PushSetting::current()->vapid_public_key,
        ...$extra,
    ]);
}

it('keeps a guest\'s subscription with the browser it was made in, while web push is on', function () {
    pushReady();
    $hash = asGuestBrowser();
    $sent = browserPushSubscription();

    subscribeFromSite($sent)->assertOk()->assertJson(['subscribed' => true]);

    $kept = PushSubscription::query()->sole();

    expect($kept->user_id)->toBeNull()
        ->and($kept->visitor_hash)->toBe($hash)
        ->and($kept->timezone)->toBe('Europe/Berlin')
        ->and($kept->locale)->toBe('en')
        ->and($kept->auth)->toBe($sent['keys']['auth']);
});

it('keeps no browser with a subscription when it doesn\'t let the site measure', function () {
    pushReady();
    $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off');

    subscribeFromSite(browserPushSubscription())->assertOk();

    expect(PushSubscription::query()->sole()->visitor_hash)->toBeNull();
});

it('keeps no browser with a subscription or a seen sent with the cookies from before measurement was turned off', function () {
    pushReady();
    $hash = asGuestBrowser();
    $sent = browserPushSubscription();

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])->assertNoContent();
    // On their way while the switch was saved: they still carry measurement on.
    app('cookie')->flushQueuedCookies();

    subscribeFromSite($sent)->assertOk();

    expect(PushSubscription::query()->sole()->visitor_hash)->toBeNull();

    $this->withCredentials()->postJson('/push/subscriptions/seen', ['endpoint' => $sent['endpoint'], 'auth' => $sent['keys']['auth']])->assertOk();

    expect(PushSubscription::query()->sole()->visitor_hash)->toBeNull();

    // Turned back on, the browser is kept again.
    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => true])->assertNoContent();
    app('cookie')->flushQueuedCookies();
    $this->withCredentials()->postJson('/push/subscriptions/seen', ['endpoint' => $sent['endpoint'], 'auth' => $sent['keys']['auth']])->assertOk();

    expect(PushSubscription::query()->sole()->visitor_hash)->toBe($hash);

    // The Notifications page says seen the same way.
    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])->assertNoContent();
    app('cookie')->flushQueuedCookies();
    Livewire::withCookies([(string) config('games.visitor_cookie.name') => 'GuestBrowserToken00000000000000000000001'])
        ->test(NotificationSettingsPage::class)->call('identify', $sent)->assertSet('subscriptionId', PushSubscription::query()->sole()->id);

    expect(PushSubscription::query()->sole()->visitor_hash)->toBeNull();
});

it('gives no browser its visitor cookie from the daily seen, only from subscribing', function () {
    pushReady();
    $sent = browserPushSubscription();
    PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth'], 'visitor_hash' => null]);

    $this->withCredentials()->postJson('/push/subscriptions/seen', ['endpoint' => $sent['endpoint'], 'auth' => $sent['keys']['auth']])
        ->assertExactJson(['found' => true])
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));

    expect(PushSubscription::query()->sole()->visitor_hash)->toBeNull();

    subscribeFromSite(browserPushSubscription('https://fcm.googleapis.com/fcm/send/another-browser'))->assertOk()
        ->assertCookie((string) config('games.visitor_cookie.name'));
});

it('keeps nothing while web push is off, from a guest in the Test mode, with other keys, or at an unknown service', function () {
    subscribeFromSite(browserPushSubscription())->assertStatus(409);

    pushReady(PushMode::Test);
    subscribeFromSite(browserPushSubscription())->assertStatus(409);

    pushReady();
    subscribeFromSite(browserPushSubscription(), ['key' => Base64Url::encode(P256::generate()['public_raw'])])->assertStatus(409);
    subscribeFromSite(browserPushSubscription('https://push.example.com/abc'))->assertStatus(422);
    subscribeFromSite(['endpoint' => 'https://fcm.googleapis.com/x'])->assertStatus(422);

    expect(PushSubscription::query()->count())->toBe(0);
});

it('hears a browser say it was seen, and turned notifications off, only with its own auth secret', function () {
    pushReady();
    $sent = browserPushSubscription();
    subscribeFromSite($sent)->assertOk();
    $kept = PushSubscription::query()->sole();
    $kept->forceFill(['last_seen_at' => now()->subDays(4), 'locale' => 'en'])->save();
    $member = User::factory()->create();

    $this->actingAs($member)->withCredentials()
        ->postJson('/push/subscriptions/seen', ['endpoint' => $sent['endpoint'], 'auth' => Base64Url::encode(random_bytes(16)), 'standalone' => true])->assertOk()->assertExactJson(['found' => false]);

    expect($kept->refresh()->last_seen_at->isToday())->toBeFalse()->and($kept->user_id)->toBeNull();

    $this->actingAs($member)->postJson('/push/subscriptions/seen', ['endpoint' => strtoupper('https://FCM.googleapis.com').'/fcm/send/site-browser', 'auth' => $sent['keys']['auth'], 'standalone' => true, 'timezone' => 'Asia/Calcutta'])->assertOk()->assertExactJson(['found' => true]);

    expect($kept->refresh()->last_seen_at->isToday())->toBeTrue()
        ->and($kept->user_id)->toBe($member->id)
        ->and($kept->installed_app)->toBeTrue()
        ->and($kept->timezone)->toBe('Asia/Calcutta');

    $this->deleteJson('/push/subscriptions', ['endpoint' => $sent['endpoint'], 'auth' => Base64Url::encode(random_bytes(16))])->assertNoContent();

    expect($kept->refresh()->gone_at)->toBeNull();

    $this->deleteJson('/push/subscriptions', ['endpoint' => $sent['endpoint'], 'auth' => $sent['keys']['auth']])->assertNoContent();

    expect($kept->refresh()->gone_reason)->toBe(PushGoneReason::Unsubscribed);
});

it('ties a browser\'s subscriptions to the account signed in on it, and unties them on sign-out', function () {
    $hash = asGuestBrowser();
    $device = PushSubscription::factory()->create(['visitor_hash' => $hash]);
    $elsewhere = PushSubscription::factory()->create(['visitor_hash' => browserHashOf('AnotherBrowserToken000000000000000000001')]);
    $member = User::factory()->create();

    event(new Login('web', $member, false));

    expect($device->refresh()->user_id)->toBe($member->id)
        ->and($elsewhere->refresh()->user_id)->toBeNull();

    event(new Logout('web', $member));

    expect($device->refresh()->user_id)->toBeNull();
});

it('lets a device turn notifications off while nobody new may subscribe', function () {
    pushReady();
    $sent = browserPushSubscription();
    $device = PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth']]);
    PushSetting::query()->whereKey(1)->update(['mode' => PushMode::Off]);

    Livewire::test(NotificationSettingsPage::class)
        ->assertSeeHtml('data-testid="push-settings-unavailable"')
        ->assertDontSeeHtml('data-testid="push-settings-turn-on"')
        ->call('identify', $sent)
        ->assertSeeHtml('data-testid="push-settings-turn-off"')
        ->call('turnOff');

    expect($device->refresh()->gone_at)->not->toBeNull();
});

it('hides a member\'s device from them while pushes are off, unless it came with notifications on: then it still says they were turned off', function () {
    pushReady();
    $sent = browserPushSubscription();
    PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth']]);
    PushSetting::query()->whereKey(1)->update(['mode' => PushMode::Off]);
    $hidden = function (string $html): bool {
        expect(preg_match('/data-testid="push-settings-page"\s+class="([^"]*)"/', $html, $found))->toBe(1);

        return in_array('hidden', explode(' ', $found[1]), true);
    };

    $page = Livewire::actingAs(User::factory()->create())->test(NotificationSettingsPage::class, ['onProfile' => true]);
    expect($hidden($page->html()))->toBeTrue();

    $page->call('identify', $sent);
    expect($hidden($page->html()))->toBeFalse();

    $page->call('turnOff');
    expect($hidden($page->html()))->toBeFalse();
});

it('shows a guest this device\'s choices once the browser says which subscription is its own, and keeps them', function () {
    pushReady();
    $sent = browserPushSubscription();
    $device = PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth']]);

    $page = Livewire::test(NotificationSettingsPage::class)
        ->call('identify', [...$sent, 'keys' => [...$sent['keys'], 'auth' => Base64Url::encode(random_bytes(16))]])
        ->assertSet('subscriptionId', null)
        ->call('identify', $sent, true)
        ->assertSet('subscriptionId', $device->id)
        ->assertSee(__('push.kinds.rematch.title'))
        ->assertDontSee(__('push.kinds.top_of_day.title'))
        ->assertSee(__('push.settings.guest'));

    $page->call('toggleKind', 'rematch')->assertDispatched('push-settings-saved');

    expect($device->refresh()->kinds_off)->toBe(['rematch'])
        ->and($device->wants(PushKind::Rematch, now()))->toBeFalse()
        ->and($device->wants(PushKind::NewDuel, now()))->toBeTrue()
        ->and($device->installed_app)->toBeTrue();

    $page->call('toggleKind', 'rematch')->call('pause');

    expect($device->refresh()->kinds_off)->toBeNull()
        ->and($device->paused_until->isAfter(now()->addDays(6)))->toBeTrue()
        ->and($device->wants(PushKind::NewDuel, now()))->toBeFalse();

    $page->call('resume')->call('turnOff')->assertSet('subscriptionId', null)->assertDispatched('push-turned-off');

    expect($device->refresh()->paused_until)->toBeNull()
        ->and($device->gone_reason)->toBe(PushGoneReason::Unsubscribed);
});

it('carries a member\'s choice to every device they are signed in on, keeping each device\'s other choices', function () {
    pushReady();
    $member = User::factory()->create();
    $sent = browserPushSubscription();
    $phone = PushSubscription::factory()->create(['user_id' => $member->id, 'kinds_off' => ['rematch'], 'endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth']]);
    $laptop = PushSubscription::factory()->create(['user_id' => $member->id, 'kinds_off' => ['top_of_day']]);
    $someoneElse = PushSubscription::factory()->create(['user_id' => User::factory()->create()->id]);

    Livewire::actingAs($member)->test(NotificationSettingsPage::class, ['onProfile' => true])->call('identify', $sent)->call('toggleKind', 'come_back')->call('pause');

    expect($laptop->refresh()->kinds_off)->toBe(['top_of_day', 'come_back'])
        ->and($laptop->paused_until)->not->toBeNull()
        ->and($phone->refresh()->kinds_off)->toBe(['rematch', 'come_back'])
        ->and($someoneElse->refresh()->kinds_off)->toBeNull();
});

it('gives a device newly tied to a member the member\'s choices', function () {
    pushReady();
    $member = User::factory()->create();
    PushSubscription::factory()->create(['user_id' => $member->id, 'kinds_off' => ['rematch'], 'last_seen_at' => now()->subHour()]);
    $hash = asGuestBrowser();
    $guestDevice = PushSubscription::factory()->create(['visitor_hash' => $hash, 'kinds_off' => ['new_duel']]);

    event(new Login('web', $member, false));

    expect($guestDevice->refresh()->user_id)->toBe($member->id)
        ->and($guestDevice->kinds_off)->toBe(['rematch']);
});

it('offers a guest the Notifications page in the sidebar only where notifications are offered, and says so on the page itself', function () {
    $this->get('/notifications')->assertOk()->assertSee(__('push.settings.unavailable'));
    $this->get('/about')->assertOk()->assertDontSee('data-testid="sidebar-push-settings"', false);

    pushReady();

    $this->get('/about')->assertOk()->assertSee('data-testid="sidebar-push-settings"', false);
    $this->get('/notifications')->assertOk()->assertDontSee(__('push.settings.unavailable'))->assertSee(__('push.settings.turn_on'));
    // A member has them where they edit their profile.
    $this->actingAs(User::factory()->create())->get('/about')->assertDontSee('data-testid="sidebar-push-settings"', false);
});

it('renews a subscription in place when its browser replaces it, on the old one\'s auth secret alone', function () {
    pushReady();
    $member = User::factory()->create();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed');
    $kept = PushSubscription::factory()->create(['user_id' => $member->id, 'locale' => 'ru', 'kinds_off' => ['rematch'], 'endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => Base64Url::encode(random_bytes(16))], 'subscription' => $fresh])->assertNoContent();

    expect(PushSubscription::query()->count())->toBe(1);

    $response = $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();
    $renewed = PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($fresh['endpoint']))->sole();

    // The same row — what a session remembers of it — with the new address and keys, everything else kept.
    expect($response->headers->getCookies())->toBe([])
        ->and($renewed->id)->toBe($kept->id)
        ->and($renewed->user_id)->toBe($member->id)
        ->and($renewed->locale)->toBe('ru')
        ->and($renewed->kinds_off)->toBe(['rematch'])
        ->and($renewed->auth)->toBe($fresh['keys']['auth'])
        ->and($renewed->gone_at)->toBeNull();
});

it('hands a renewed subscription\'s choices and pushes to the page\'s own subscription of the new address, and leads the session there', function () {
    pushReady();
    $member = User::factory()->create();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-by-page');
    $kept = PushSubscription::factory()->create(['user_id' => $member->id, 'kinds_off' => ['rematch'], 'endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $page = PushSubscription::factory()->create(['endpoint' => $fresh['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($fresh['endpoint']), 'auth' => $fresh['keys']['auth'], 'p256dh' => $fresh['keys']['p256dh']]);
    $queued = PushDelivery::factory()->create(['subscription_id' => $kept->id, 'status' => PushDeliveryStatus::Sending]);
    $sent = PushDelivery::factory()->create(['subscription_id' => $kept->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();

    expect($page->refresh()->kinds_off)->toBe(['rematch'])
        ->and($page->user_id)->toBe($member->id)
        ->and($kept->refresh()->gone_reason)->toBe(PushGoneReason::Replaced)
        ->and($kept->replaced_by_id)->toBe($page->id)
        ->and($queued->refresh()->subscription_id)->toBe($page->id)
        ->and($sent->refresh()->subscription_id)->toBe($page->id);

    // A sign-out in the session that remembered the old one unties the new one.
    app(LinkPushSubscriptionsToAccountAction::class)->unlink(null, [$kept->id], $member);

    expect($page->refresh()->user_id)->toBeNull();
});

it('keeps an account within its devices when a browser\'s are tied to it on sign-in', function () {
    pushReady();
    config(['push.subscriptions_per_account' => 2]);
    $member = User::factory()->create();
    $older = PushSubscription::factory()->create(['user_id' => $member->id, 'last_seen_at' => now()->subDays(3)]);
    $newer = PushSubscription::factory()->create(['user_id' => $member->id, 'last_seen_at' => now()->subDay(), 'kinds_off' => ['come_back']]);
    $guest = PushSubscription::factory()->create(['visitor_hash' => browserHashOf('tiedonsignintoken0000000000000000000001'), 'last_seen_at' => now()]);

    app(LinkPushSubscriptionsToAccountAction::class)->link(browserHashOf('tiedonsignintoken0000000000000000000001'), [], $member);

    expect($guest->refresh()->user_id)->toBe($member->id)
        ->and($guest->kinds_off)->toBe(['come_back'])
        ->and($older->refresh()->gone_at)->not->toBeNull()
        ->and($newer->refresh()->gone_at)->toBeNull();
});

it('unties a shared computer that lets the site measure nothing from its last person on sign-out, by what the session saw', function () {
    pushReady();
    $member = User::factory()->create();
    $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off');
    subscribeFromSite(browserPushSubscription())->assertOk();
    $device = PushSubscription::query()->sole();
    $request = request();
    $request->setLaravelSession($session = app('session')->driver());
    $session->put('push.subscriptions', [$device->id]);

    event(new Login('web', $member, false));

    expect($device->refresh()->user_id)->toBe($member->id)->and($device->visitor_hash)->toBeNull();

    event(new Logout('web', $member));

    expect($device->refresh()->user_id)->toBeNull();
});

it('drops the browser from its subscriptions the moment it stops letting the site measure', function () {
    pushReady();
    $hash = asGuestBrowser();
    $device = PushSubscription::factory()->create(['visitor_hash' => $hash]);
    $other = PushSubscription::factory()->create(['visitor_hash' => browserHashOf('AnotherBrowserToken000000000000000000001')]);

    $this->post('/cookies/measurement', ['measuring' => '0'])->assertNoContent();

    expect($device->refresh()->visitor_hash)->toBeNull()
        ->and($device->gone_at)->toBeNull()
        ->and($other->refresh()->visitor_hash)->not->toBeNull();
});

it('moves what was queued for a renewed subscription, and how many went unopened, to the new one', function () {
    pushReady();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-again');
    $kept = PushSubscription::factory()->create(['unopened_in_row' => 3, 'last_sent_at' => now()->subDay(), 'endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $queued = PushDelivery::factory()->for($kept, 'subscription')->create();

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();
    $renewed = PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($fresh['endpoint']))->sole();

    expect($renewed->unopened_in_row)->toBe(3)
        ->and($renewed->last_sent_at)->not->toBeNull()
        ->and($queued->refresh()->subscription_id)->toBe($renewed->id);

    // Said again — the old one is gone now — it changes nothing.
    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => browserPushSubscription('https://fcm.googleapis.com/fcm/send/third')])->assertNoContent();

    expect(PushSubscription::query()->active()->count())->toBe(1);
});

it('changes nothing for the same renewal told twice', function () {
    pushReady();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-twice');
    $kept = PushSubscription::factory()->create(['endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $report = ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh];

    $this->postJson('/push/subscriptions/renew', $report)->assertNoContent();
    $this->postJson('/push/subscriptions/renew', $report)->assertNoContent();

    expect($kept->refresh()->gone_at)->toBeNull()
        ->and($kept->replaced_by_id)->toBeNull()
        ->and($kept->endpoint_hash)->toBe(PushSubscription::hashOf($fresh['endpoint']));
});

it('moves every push of a renewed device to the page\'s row, a day both have keeping the one further on its way', function () {
    pushReady();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-same-day');
    $kept = PushSubscription::factory()->create(['endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $page = PushSubscription::factory()->create(['endpoint' => $fresh['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($fresh['endpoint']), 'auth' => $fresh['keys']['auth'], 'p256dh' => $fresh['keys']['p256dh']]);
    $push = fn (PushSubscription $row, string $day, PushDeliveryStatus $status): PushDelivery => PushDelivery::factory()->create(['subscription_id' => $row->id, 'local_day' => $day, 'status' => $status, 'sent_at' => $status === PushDeliveryStatus::Sent ? now() : null, 'claimed_at' => $status === PushDeliveryStatus::Sending ? now() : null]);
    $yesterday = $push($kept, '2026-12-11', PushDeliveryStatus::Sent);
    // The old row's went out: it keeps the day, and the page's queued one ends.
    $today = $push($kept, '2026-12-12', PushDeliveryStatus::Sent);
    $pagesToday = $push($page, '2026-12-12', PushDeliveryStatus::Pending);
    // The old row's is only queued: it ends, the page's keeps the day.
    $tomorrow = $push($kept, '2026-12-13', PushDeliveryStatus::Pending);
    $pagesTomorrow = $push($page, '2026-12-13', PushDeliveryStatus::Sent);
    // The old row's is being sent: it goes on at the page's row, and the page's queued one ends.
    $later = $push($kept, '2026-12-14', PushDeliveryStatus::Sending);
    $pagesLater = $push($page, '2026-12-14', PushDeliveryStatus::Pending);
    // Both went: the page's keeps the day, the old row's stays in the device's history all the same.
    $both = $push($kept, '2026-12-15', PushDeliveryStatus::Sent);
    $pagesBoth = $push($page, '2026-12-15', PushDeliveryStatus::Sent);
    // The page's went and the old row's is still being sent: the old row's ends, never to be sent again.
    $last = $push($kept, '2026-12-16', PushDeliveryStatus::Sending);
    $pagesLast = $push($page, '2026-12-16', PushDeliveryStatus::Sent);
    // The old row's is queued and the page's ended without reaching anyone: the old row's keeps the day.
    $queued = $push($kept, '2026-12-17', PushDeliveryStatus::Pending);
    $pagesCancelled = $push($page, '2026-12-17', PushDeliveryStatus::Cancelled);
    // The page's was tried and refused, so it may have reached the phone: it keeps the day, and the old row's queued one ends.
    $refusedQueued = $push($kept, '2026-12-18', PushDeliveryStatus::Pending);
    $pagesRefused = PushDelivery::factory()->create(['subscription_id' => $page->id, 'local_day' => '2026-12-18', 'status' => PushDeliveryStatus::Failed, 'attempts' => 1]);
    // The old row's is queued again after a failed try: it keeps the day, and the page's untried one ends.
    $retried = PushDelivery::factory()->create(['subscription_id' => $kept->id, 'local_day' => '2026-12-19', 'status' => PushDeliveryStatus::Pending, 'attempts' => 1]);
    $pagesUntried = $push($page, '2026-12-19', PushDeliveryStatus::Pending);
    // The old row's went out and the page's is queued again after a failed try: the old row's keeps the day, so the retry never makes it a second push.
    $sentFirst = $push($kept, '2026-12-20', PushDeliveryStatus::Sent);
    $pagesRetried = PushDelivery::factory()->create(['subscription_id' => $page->id, 'local_day' => '2026-12-20', 'status' => PushDeliveryStatus::Pending, 'attempts' => 1]);
    // The old row's went out and the page's is still being sent: the old row's keeps the day, and the page's ends, never to be tried again.
    $sentBefore = $push($kept, '2026-12-21', PushDeliveryStatus::Sent);
    $pagesSending = $push($page, '2026-12-21', PushDeliveryStatus::Sending);

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();

    expect(PushDelivery::query()->where('subscription_id', $kept->id)->exists())->toBeFalse()
        ->and($yesterday->refresh()->subscription_id)->toBe($page->id)
        ->and($today->refresh()->only(['local_day', 'status']))->toBe(['local_day' => '2026-12-12', 'status' => PushDeliveryStatus::Sent])
        ->and($pagesToday->refresh()->only(['local_day', 'status']))->toBe(['local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($tomorrow->refresh()->only(['local_day', 'status']))->toBe(['local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($pagesTomorrow->refresh()->only(['local_day', 'status']))->toBe(['local_day' => '2026-12-13', 'status' => PushDeliveryStatus::Sent])
        ->and($later->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => '2026-12-14', 'status' => PushDeliveryStatus::Sending])
        ->and($pagesLater->refresh()->status)->toBe(PushDeliveryStatus::Gone)
        ->and($both->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => null, 'status' => PushDeliveryStatus::Sent])
        ->and($pagesBoth->refresh()->local_day)->toBe('2026-12-15')
        ->and($last->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($pagesLast->refresh()->only(['local_day', 'status']))->toBe(['local_day' => '2026-12-16', 'status' => PushDeliveryStatus::Sent])
        ->and($queued->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => '2026-12-17', 'status' => PushDeliveryStatus::Pending])
        ->and($pagesCancelled->refresh()->only(['local_day', 'status']))->toBe(['local_day' => null, 'status' => PushDeliveryStatus::Cancelled])
        ->and($refusedQueued->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($pagesRefused->refresh()->only(['local_day', 'status']))->toBe(['local_day' => '2026-12-18', 'status' => PushDeliveryStatus::Failed])
        ->and($retried->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => '2026-12-19', 'status' => PushDeliveryStatus::Pending])
        ->and($pagesUntried->refresh()->only(['local_day', 'status']))->toBe(['local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($sentFirst->refresh()->only(['subscription_id', 'local_day', 'status']))->toBe(['subscription_id' => $page->id, 'local_day' => '2026-12-20', 'status' => PushDeliveryStatus::Sent])
        ->and($pagesRetried->refresh()->only(['local_day', 'status']))->toBe(['local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($sentBefore->refresh()->only(['local_day', 'status']))->toBe(['local_day' => '2026-12-21', 'status' => PushDeliveryStatus::Sent])
        ->and($pagesSending->refresh()->only(['local_day', 'status']))->toBe(['local_day' => null, 'status' => PushDeliveryStatus::Gone])
        ->and($kept->refresh()->replaced_by_id)->toBe($page->id);
});

it('leaves the page\'s own subscription its member, choices and nobody else\'s pushes when a renewal reaches it', function () {
    pushReady();
    [$first, $second] = User::factory()->count(2)->create()->all();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-to-a-member');
    $kept = PushSubscription::factory()->create(['user_id' => $first->id, 'kinds_off' => ['rematch'], 'endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth'], 'unopened_in_row' => 3]);
    $page = PushSubscription::factory()->create(['user_id' => $second->id, 'kinds_off' => ['come_back'], 'endpoint' => $fresh['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($fresh['endpoint']), 'auth' => $fresh['keys']['auth'], 'p256dh' => $fresh['keys']['p256dh']]);
    $sent = PushDelivery::factory()->create(['subscription_id' => $kept->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    $queued = PushDelivery::factory()->create(['subscription_id' => $kept->id, 'status' => PushDeliveryStatus::Pending]);
    $sending = PushDelivery::factory()->create(['subscription_id' => $kept->id, 'status' => PushDeliveryStatus::Sending, 'claimed_at' => now()]);

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();

    expect($page->refresh()->user_id)->toBe($second->id)
        ->and($page->kinds_off)->toBe(['come_back'])
        ->and($page->unopened_in_row)->toBe(3)
        ->and($kept->refresh()->replaced_by_id)->toBe($page->id)
        // The first member's pushes stay theirs, and go when their account does; one queued or being sent ends there and then.
        ->and($sent->refresh()->subscription_id)->toBe($kept->id)
        ->and($queued->refresh()->subscription_id)->toBe($kept->id)
        ->and($queued->status)->toBe(PushDeliveryStatus::Gone)
        ->and($sending->refresh()->status)->toBe(PushDeliveryStatus::Gone)
        ->and($sent->status)->toBe(PushDeliveryStatus::Sent);

    app(AnonymizeUserAccountAction::class)->execute($first);

    expect(PushDelivery::query()->whereKey([$sent->id, $queued->id, $sending->id])->exists())->toBeFalse();
});

it('keeps an account within its devices when a browser it signed in on says it was seen', function () {
    pushReady();
    config(['push.subscriptions_per_account' => 1]);
    $member = User::factory()->create();
    $other = PushSubscription::factory()->create(['user_id' => $member->id, 'last_seen_at' => now()->subDay()]);
    $sent = browserPushSubscription();
    $device = PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth']]);

    $this->actingAs($member)->postJson('/push/subscriptions/seen', ['endpoint' => $sent['endpoint'], 'auth' => $sent['keys']['auth']])->assertOk();

    expect($device->refresh()->user_id)->toBe($member->id)
        ->and($device->gone_at)->toBeNull()
        ->and($other->refresh()->gone_at)->not->toBeNull();
});

it('takes a renewal still being told for a subscription its push service already ended at the old address', function () {
    pushReady();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-after-gone');
    $kept = PushSubscription::factory()->create(['endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth'], 'gone_at' => now(), 'gone_reason' => PushGoneReason::Service]);
    $off = PushSubscription::factory()->create(['endpoint' => 'https://fcm.googleapis.com/fcm/send/turned-off', 'endpoint_hash' => PushSubscription::hashOf('https://fcm.googleapis.com/fcm/send/turned-off'), 'auth' => $old['keys']['auth'], 'gone_at' => now(), 'gone_reason' => PushGoneReason::Unsubscribed]);

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();
    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => 'https://fcm.googleapis.com/fcm/send/turned-off', 'auth' => $old['keys']['auth']], 'subscription' => browserPushSubscription('https://fcm.googleapis.com/fcm/send/never')])->assertNoContent();

    expect($kept->refresh()->gone_at)->toBeNull()
        ->and($kept->endpoint_hash)->toBe(PushSubscription::hashOf($fresh['endpoint']))
        ->and($off->refresh()->gone_reason)->toBe(PushGoneReason::Unsubscribed);
});

it('keeps a guest\'s choices made back to all on when a renewal reaches their page\'s subscription', function () {
    pushReady();
    $old = browserPushSubscription();
    $fresh = browserPushSubscription('https://fcm.googleapis.com/fcm/send/renewed-to-all-on');
    $kept = PushSubscription::factory()->create(['kinds_off' => ['rematch'], 'endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $page = PushSubscription::factory()->create(['kinds_off' => ['rematch'], 'endpoint' => $fresh['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($fresh['endpoint']), 'auth' => $fresh['keys']['auth'], 'p256dh' => $fresh['keys']['p256dh']]);
    app(SetPushChoicesAction::class)->toggle($page, null, PushKind::Rematch);

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();

    // The renewal went through to the page's row — and left its choices as its person made them.
    expect($kept->refresh()->gone_reason)->toBe(PushGoneReason::Replaced)
        ->and($kept->replaced_by_id)->toBe($page->id)
        ->and($page->refresh()->kinds_off)->toBeNull()
        ->and($page->choices_set_at)->not->toBeNull();
});

it('says a subscription seen is not found when its browser renewed it between being found and being locked', function () {
    pushReady();
    $sent = browserPushSubscription();
    $device = PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth'], 'last_seen_at' => now()->subDays(3)]);
    $moved = false;
    // The renewal lands right after the subscription is found by its old address.
    PushSubscription::retrieved(function (PushSubscription $found) use (&$moved): void {
        if (! $moved) {
            $moved = true;
            PushSubscription::query()->whereKey($found->id)->update(['endpoint_hash' => PushSubscription::hashOf('https://fcm.googleapis.com/fcm/send/moved')]);
        }
    });

    $this->postJson('/push/subscriptions/seen', ['endpoint' => $sent['endpoint'], 'auth' => $sent['keys']['auth']])->assertOk()->assertExactJson(['found' => false]);

    expect($moved)->toBeTrue()
        ->and($device->refresh()->last_seen_at->isToday())->toBeFalse();
});

it('unties an ended subscription on sign-out, so a renewal brings it back to nobody, and ends it with new keys', function () {
    pushReady();
    $member = User::factory()->create();
    $old = browserPushSubscription();
    $kept = PushSubscription::factory()->create(['user_id' => $member->id, 'endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth'], 'gone_at' => now(), 'gone_reason' => PushGoneReason::Service]);

    app(LinkPushSubscriptionsToAccountAction::class)->unlink(null, [$kept->id], $member);
    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => browserPushSubscription('https://fcm.googleapis.com/fcm/send/back-to-nobody')])->assertNoContent();

    expect($kept->refresh()->user_id)->toBeNull()
        ->and($kept->gone_at)->toBeNull();

    $kept->forceFill(['gone_at' => now(), 'gone_reason' => PushGoneReason::Service])->save();
    $admin = User::factory()->admin()->create();
    // Keys that can't be read any more are the one case new ones are made over old: every renewable row ends with them.
    PushSetting::query()->whereKey(1)->update(['vapid_private_key' => 'unreadable']);
    app(CreatePushKeysAction::class)->handle($admin, PushSetting::current()->lock_version);

    expect($kept->refresh()->gone_reason)->toBe(PushGoneReason::KeysReplaced);
});

it('gives a member\'s choices to their devices a renewal could still bring back, and pauses only this device once it is untied', function () {
    pushReady();
    $member = User::factory()->create();
    $here = PushSubscription::factory()->create(['user_id' => $member->id]);
    $ended = PushSubscription::factory()->create(['user_id' => $member->id, 'gone_at' => now(), 'gone_reason' => PushGoneReason::Service]);

    app(SetPushChoicesAction::class)->toggle($here, $member, PushKind::Rematch);

    expect($ended->refresh()->kinds_off)->toBe(['rematch']);

    // Signed out on another tab after this page read the device: the pause is this device's alone.
    $stale = $here->fresh();
    PushSubscription::query()->whereKey($here->id)->update(['user_id' => null]);
    app(SetPushChoicesAction::class)->pause($stale, $member, true);

    expect($here->refresh()->paused_until)->not->toBeNull()
        ->and($ended->refresh()->paused_until)->toBeNull();
});

it('tells the worker to try a renewal again later when it deadlocks on every try', function () {
    pushReady();
    $old = browserPushSubscription();
    $kept = PushSubscription::factory()->create(['endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $reads = 0;
    // Found once to be renewed; every try's read of it under its lock then meets a deadlock.
    PushSubscription::retrieved(function (PushSubscription $found) use ($kept, &$reads): void {
        if ($found->is($kept) && ++$reads > 1) {
            throw new QueryException((string) config('database.default'), 'select * from push_subscriptions for update', [], new PDOException('deadlock detected'));
        }
    });

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => browserPushSubscription('https://fcm.googleapis.com/fcm/send/deadlocked')])
        ->assertStatus(503)
        ->assertHeader('Retry-After', '60');

    // A test's transaction holds the renewal's, so the database's own retries don't run here: the first deadlock answers.
    expect($reads)->toBeGreaterThan(1)
        ->and(PushSubscription::query()->whereKey($kept->id)->value('endpoint_hash'))->toBe(PushSubscription::hashOf($old['endpoint']));
});

it('tells the worker to try a renewal again later when its rows kept changing', function () {
    pushReady();
    $old = browserPushSubscription();
    $kept = PushSubscription::factory()->create(['endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth']]);
    $members = User::factory()->count(3)->create()->modelKeys();
    // Each try reads the row's member, then another sign-in ties the row to someone else before its lock.
    DB::listen(function (QueryExecuted $query) use ($kept, &$members): void {
        if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'push_subscriptions') && str_contains($query->sql, 'user_id') && in_array($kept->id, $query->bindings, true) && $members !== []) {
            PushSubscription::query()->whereKey($kept->id)->update(['user_id' => array_shift($members)]);
        }
    });

    $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => browserPushSubscription('https://fcm.googleapis.com/fcm/send/busy')])
        ->assertStatus(503)
        ->assertHeader('Retry-After', '60');

    // Nothing written: the worker keeps the renewal and tells it again.
    expect($kept->refresh()->endpoint_hash)->toBe(PushSubscription::hashOf($old['endpoint']));
});

it('brings a device back untied when a guest subscribes on it after its member signed out', function () {
    pushReady();
    $member = User::factory()->create();
    $kept = PushSubscription::factory()->create(['user_id' => $member->id, 'last_seen_at' => now()]);
    $sent = browserPushSubscription();
    $retired = PushSubscription::factory()->create(['user_id' => $member->id, 'endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth'], 'p256dh' => $sent['keys']['p256dh'], 'gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced]);

    subscribeFromSite($sent)->assertOk();

    expect($retired->refresh()->gone_at)->toBeNull()
        ->and($retired->user_id)->toBeNull()
        ->and($kept->refresh()->gone_at)->toBeNull();
});

it('keeps every push with the row its device had, however the old row is used again', function () {
    pushReady();
    $old = browserPushSubscription();
    $first = browserPushSubscription('https://fcm.googleapis.com/fcm/send/first-renewal');
    $second = browserPushSubscription('https://fcm.googleapis.com/fcm/send/second-renewal');
    $device = PushSubscription::factory()->create(['endpoint' => $old['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($old['endpoint']), 'auth' => $old['keys']['auth'], 'p256dh' => $old['keys']['p256dh']]);
    $pageRow = fn (array $fresh) => PushSubscription::factory()->create(['endpoint' => $fresh['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($fresh['endpoint']), 'auth' => $fresh['keys']['auth'], 'p256dh' => $fresh['keys']['p256dh']]);
    $renew = fn (array $fresh) => $this->postJson('/push/subscriptions/renew', ['old' => ['endpoint' => $old['endpoint'], 'auth' => $old['keys']['auth']], 'subscription' => $fresh])->assertNoContent();
    $before = PushDelivery::factory()->create(['subscription_id' => $device->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    $b = $pageRow($first);

    $renew($first);

    expect($before->refresh()->subscription_id)->toBe($b->id)
        ->and($device->refresh()->replaced_by_id)->toBe($b->id);

    // The old address comes back into use, with a link to nowhere, and is renewed again elsewhere in the same second.
    subscribeFromSite($old)->assertOk();

    expect($device->refresh()->gone_at)->toBeNull()
        ->and($device->replaced_by_id)->toBeNull();

    $after = PushDelivery::factory()->create(['subscription_id' => $device->id, 'status' => PushDeliveryStatus::Sent, 'sent_at' => now()]);
    $c = $pageRow($second);
    $renew($second);
    $b->refresh()->forceFill(['unopened_in_row' => 3])->save();
    $c->refresh()->forceFill(['unopened_in_row' => 2])->save();

    expect($before->refresh()->subscription_id)->toBe($b->id)
        ->and($after->refresh()->subscription_id)->toBe($c->id);

    app(MarkPushOpenedAction::class)->handle($before->id);

    expect($b->refresh()->unopened_in_row)->toBe(0)
        ->and($c->refresh()->unopened_in_row)->toBe(2);

    app(MarkPushOpenedAction::class)->handle($after->id);

    expect($c->refresh()->unopened_in_row)->toBe(0);
});

it('follows on sign-in and sign-out every renewal since the row the session remembers, never round in a circle', function () {
    pushReady();
    $member = User::factory()->create();
    $c = PushSubscription::factory()->create();
    $b = PushSubscription::factory()->create(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $c->id]);
    $a = PushSubscription::factory()->create(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $b->id]);

    app(LinkPushSubscriptionsToAccountAction::class)->link(null, [$a->id], $member);

    expect($c->refresh()->user_id)->toBe($member->id);

    app(LinkPushSubscriptionsToAccountAction::class)->unlink(null, [$a->id], $member);

    expect($c->refresh()->user_id)->toBeNull();

    // A circle a bug could leave behind ends where it closes, and still reaches every row on it.
    $c->forceFill(['user_id' => $member->id, 'gone_at' => now(), 'gone_reason' => PushGoneReason::Service, 'replaced_by_id' => $a->id])->save();

    app(LinkPushSubscriptionsToAccountAction::class)->unlink(null, [$a->id], $member);

    expect($c->refresh()->user_id)->toBeNull();
});

it('ties on sign-in the row a renewal moved the device to while the session\'s rows were being read', function () {
    pushReady();
    $member = User::factory()->create();
    $a = PushSubscription::factory()->create();
    $b = PushSubscription::factory()->create();
    $renewed = false;
    // The renewal commits right after the session's rows were followed, before the rows to tie are read.
    DB::listen(function (QueryExecuted $query) use ($a, $b, &$renewed): void {
        if (! $renewed && preg_match('/^select [`"]?replaced_by_id/i', $query->sql) === 1) {
            $renewed = true;
            PushSubscription::query()->whereKey($a->id)->update(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $b->id]);
        }
    });

    app(LinkPushSubscriptionsToAccountAction::class)->link(null, [$a->id], $member);

    expect($renewed)->toBeTrue()
        ->and($b->refresh()->user_id)->toBe($member->id)
        ->and($a->refresh()->user_id)->toBeNull();
});

it('ties on sign-in the row a renewal moved the device to after it was found, before it was locked', function () {
    pushReady();
    $member = User::factory()->create();
    $model = PushSubscription::factory()->create(['user_id' => $member->id, 'kinds_off' => ['rematch'], 'choices_set_at' => now()]);
    $a = PushSubscription::factory()->create();
    $b = PushSubscription::factory()->create();
    $renewed = false;
    PushSubscription::retrieved(function (PushSubscription $found) use ($a, $b, &$renewed): void {
        if (! $renewed && $found->is($a)) {
            $renewed = true;
            PushSubscription::query()->whereKey($a->id)->update(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $b->id]);
        }
    });

    app(LinkPushSubscriptionsToAccountAction::class)->link(null, [$a->id], $member);

    expect($renewed)->toBeTrue()
        ->and($b->refresh()->user_id)->toBe($member->id)
        ->and($b->kinds_off)->toBe(['rematch'])
        ->and($a->refresh()->user_id)->toBeNull()
        ->and($model->refresh()->gone_at)->toBeNull();
});

it('ties nothing on sign-in for a row ended other than by a renewal', function () {
    pushReady();
    $member = User::factory()->create();
    $retired = PushSubscription::factory()->create(['gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced]);
    $off = PushSubscription::factory()->create(['gone_at' => now(), 'gone_reason' => PushGoneReason::Unsubscribed]);

    app(LinkPushSubscriptionsToAccountAction::class)->link(null, [$retired->id, $off->id], $member);

    expect($retired->refresh()->user_id)->toBeNull()
        ->and($off->refresh()->user_id)->toBeNull();
});

it('never follows on sign-out a link from a row brought back into use since', function () {
    pushReady();
    $member = User::factory()->create();
    $stale = PushSubscription::factory()->create(['user_id' => $member->id]);
    $sent = browserPushSubscription();
    $row = PushSubscription::factory()->create(['endpoint' => $sent['endpoint'], 'endpoint_hash' => PushSubscription::hashOf($sent['endpoint']), 'auth' => $sent['keys']['auth'], 'p256dh' => $sent['keys']['p256dh'], 'gone_at' => now(), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $stale->id]);

    // Replaced, back in use, then turned off within the same second: its old link leads nowhere now.
    subscribeFromSite($sent)->assertOk();
    $row->refresh()->forceFill(['gone_at' => now(), 'gone_reason' => PushGoneReason::Unsubscribed])->save();

    app(LinkPushSubscriptionsToAccountAction::class)->unlink(null, [$row->id], $member);

    expect($row->replaced_by_id)->toBeNull()
        ->and($stale->refresh()->user_id)->toBe($member->id);
});

it('deletes a device\'s subscription 400 days after it ended, and keeps every other', function () {
    $now = CarbonImmutable::parse('2026-12-13 12:00', 'UTC');
    $newer = PushSubscription::factory()->create(['gone_at' => $now->subDays(401), 'gone_reason' => PushGoneReason::Unsubscribed]);
    // An older row a renewal ended, leading to the one above: both go.
    PushSubscription::factory()->create(['gone_at' => $now->subDays(410), 'gone_reason' => PushGoneReason::Replaced, 'replaced_by_id' => $newer->id]);
    $recent = PushSubscription::factory()->create(['gone_at' => $now->subDays(399), 'gone_reason' => PushGoneReason::Service]);
    $quiet = PushSubscription::factory()->create(['last_seen_at' => $now->subDays(500)]);

    expect(app(PurgePushRecordsAction::class)->handle($now))->toBe(2)
        ->and(PushSubscription::query()->orderBy('id')->pluck('id')->all())->toBe([$recent->id, $quiet->id]);
});

it('keeps a subscription brought back between the purge reading it and deleting it', function () {
    $now = CarbonImmutable::parse('2026-12-13 12:00', 'UTC');
    $ended = PushSubscription::factory()->create(['gone_at' => $now->subDays(401), 'gone_reason' => PushGoneReason::Unsubscribed]);
    $revived = false;

    // Right after the purge reads which rows to delete, a renewal brings the subscription back.
    DB::listen(function (QueryExecuted $query) use ($ended, &$revived): void {
        if (! $revived && preg_match('/^select\W+(?:"|`)?id(?:"|`)?\W+from\W+push_subscriptions\b/i', $query->sql) === 1) {
            $revived = true;
            PushSubscription::query()->whereKey($ended->id)->update(['gone_at' => null, 'gone_reason' => null]);
        }
    });

    expect(app(PurgePushRecordsAction::class)->handle($now))->toBe(0)
        ->and($revived)->toBeTrue()
        ->and(PushSubscription::query()->whereKey($ended->id)->exists())->toBeTrue();
});
