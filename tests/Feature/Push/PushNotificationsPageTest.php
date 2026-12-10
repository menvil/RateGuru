<?php

use App\Enums\PushDeliveryStatus;
use App\Enums\PushMode;
use App\Enums\UserRole;
use App\Filament\Pages\PushNotificationsPage;
use App\Models\PushDelivery;
use App\Models\PushSetting;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Push\Base64Url;
use App\Support\Push\P256;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Growth → Notifications: an active administrator makes the keys, sets the
 * mode, subscribes this browser and sends a test to their own devices; the
 * page never shows the private key, and nobody else opens it.
 */

beforeEach(function () {
    bindFakeHostResolver(['fcm.googleapis.com' => ['142.250.74.42']]);
    Http::preventStrayRequests();
});

function browserSubscription(): array
{
    return [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/admin:'.str_repeat('a', 120),
        'expirationTime' => null,
        'keys' => ['p256dh' => Base64Url::encode(P256::generate()['public_raw']), 'auth' => Base64Url::encode(random_bytes(16))],
    ];
}

it('opens for an active administrator only', function () {
    $this->actingAs(User::factory()->admin()->create())->get(PushNotificationsPage::getUrl())->assertOk()->assertSee('Create keys');
    $this->actingAs(User::factory()->moderator()->create())->get(PushNotificationsPage::getUrl())->assertForbidden();
});

it('makes the keys, then lets the administrator choose who gets notifications', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class);

    $page->call('setMode', 'test')->assertDispatched('rg-admin-toast', tone: 'danger');

    $page->call('createKeys')->call('setMode', 'test')->assertDispatched('rg-admin-toast', message: 'Notifications: Test');

    $settings = PushSetting::current();

    expect($settings->mode)->toBe(PushMode::Test)
        ->and($page->html())->toContain((string) $settings->vapid_public_key)
        ->and($page->html())->not->toContain('PRIVATE KEY');
});

it('subscribes this browser and sends a test to every device of the administrator at once', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class)->call('createKeys')->call('setMode', 'test');
    Http::fake(['https://fcm.googleapis.com/*' => Http::response('', 201)]);

    $page->call('subscribeBrowser', browserSubscription(), 'Europe/Kiev', false, PushSetting::current()->vapid_public_key)->assertDispatched('rg-admin-toast', message: 'This browser is subscribed');

    $subscription = PushSubscription::query()->sole();

    expect($subscription->user_id)->toBe($admin->id)
        ->and($subscription->timezone)->toBe('Europe/Kiev');

    $page->call('sendTest')->assertDispatched('rg-admin-toast', message: 'Test sent to 1 device');

    $test = PushDelivery::query()->sole();

    expect($test->status)->toBe(PushDeliveryStatus::Sent)
        ->and($test->url)->toBe('/admin/notifications')
        ->and($page->html())->toContain('Recent tests');

    Http::assertSentCount(1);
});

it('refuses a browser whose push service is not one notifications are sent to', function () {
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(PushNotificationsPage::class)->call('createKeys')->call('setMode', 'test');

    $page->call('subscribeBrowser', [...browserSubscription(), 'endpoint' => 'https://push.example.com/abc'], 'UTC', false, PushSetting::current()->vapid_public_key)
        ->assertDispatched('rg-admin-toast', tone: 'danger');

    expect(PushSubscription::query()->count())->toBe(0);
});

it('removes one of the administrator\'s own devices, and nobody else\'s', function () {
    $admin = User::factory()->admin()->create();
    $mine = PushSubscription::factory()->create(['user_id' => $admin->id]);
    $theirs = PushSubscription::factory()->create(['user_id' => User::factory()->admin()->create()->id]);
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class);

    $page->call('removeDevice', $theirs->id)->call('removeDevice', $mine->id);

    expect($mine->refresh()->gone_at)->not->toBeNull()
        ->and($theirs->refresh()->gone_at)->toBeNull();
});

it('says so when no device of the administrator is subscribed to test', function () {
    Livewire::actingAs(User::factory()->admin()->create())->test(PushNotificationsPage::class)->call('createKeys')
        ->call('sendTest')->assertDispatched('rg-admin-toast', message: 'None of your devices is subscribed. Subscribe this browser first.');

    Http::assertNothingSent();
});

it('refuses every call of an administrator who has lost the role since the page was drawn', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class);

    $admin->forceFill(['role' => UserRole::User])->save();

    $page->call('createKeys')->assertForbidden();

    expect(PushSetting::current()->hasKeys())->toBeFalse();
});

it('keeps the settings version out of the browser\'s reach', function () {
    Livewire::actingAs(User::factory()->admin()->create())->test(PushNotificationsPage::class)
        ->set('lockVersion', 99);
})->throws(CannotUpdateLockedPropertyException::class);

it('sends no test and offers no subscribing while the private key can\'t be read', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class)->call('createKeys');
    PushSubscription::factory()->create(['user_id' => $admin->id]);
    PushSetting::query()->whereKey(1)->update(['vapid_private_key' => 'eyJpdiI6Im5vdCBvdXJzIn0=']);

    $page->call('sendTest')->assertDispatched('rg-admin-toast', message: 'There are no keys to sign with: create them first.');

    expect($page->html())->toContain('Create new keys')->not->toContain('Subscribe this browser')
        ->and(PushDelivery::query()->count())->toBe(0);
});

it('offers no subscribing while web push is off, and still a test to the devices already subscribed', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(PushNotificationsPage::class)->call('createKeys');
    PushSubscription::factory()->create(['user_id' => $admin->id]);

    expect($page->html())->toContain('Choose Test or On above to subscribe a device.')
        // Alpine binds disabled once it starts: the binding keeps it while the mode is off.
        ->and($page->html())->toContain('x-bind:disabled="busy || true"')
        ->and($page->html())->toMatch('/<button[^>]*disabled[^>]*>\s*(<!--.*?-->\s*)*<svg[^>]*>.*?<\/svg>\s*(<!--.*?-->\s*)*Subscribe this browser/s');
});

it('lets a browser subscribe once the mode is Test', function () {
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(PushNotificationsPage::class)->call('createKeys')->call('setMode', 'test');

    expect($page->html())->toContain('x-bind:disabled="busy || false"')->not->toContain('Choose Test or On above to subscribe a device.');
});
