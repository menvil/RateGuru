<?php

use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Push\ForgetPushBrowserAction;
use App\Actions\Push\PurgePushRecordsAction;
use App\Enums\PushMode;
use App\Enums\PushOffer;
use App\Filament\Pages\PushNotificationsPage;
use App\Models\AppHandover;
use App\Models\AppOpen;
use App\Models\PushAsk;
use App\Models\PushSetting;
use App\Models\User;
use App\Support\Privacy\MeasurementChoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * Installing the site as an app (docs/architecture/push.md, "Installing the
 * app"): the offer where the administrator turned it on, the hand-over an
 * iPhone's Home Screen app starts with, the app's daily opens and who has it.
 */

const INSTALL_BROWSER = 'installbrowsertoken000000000000000000001';

function offerInstalling(PushMode $mode = PushMode::On, ?array $platforms = null): void
{
    // The one row is row 1, whatever the sequence says.
    (PushSetting::query()->find(1) ?? (new PushSetting)->forceFill(['id' => 1, 'mode' => PushMode::Off, 'lock_version' => 1]))
        ->forceFill(['install_mode' => $mode, 'install_platforms' => $platforms])->save();
}

it('draws the install offer only where installing is offered, for the devices chosen', function () {
    $this->get('/about')->assertOk()->assertDontSee('data-testid="app-install"', false);

    offerInstalling(PushMode::Test, ['ios', 'android']);
    $this->get('/about')->assertOk()->assertDontSee('data-testid="app-install"', false);

    $this->actingAs(User::factory()->admin()->create())->get('/about')->assertOk()
        ->assertSee('data-testid="app-install"', false)
        ->assertSee('rgAppInstall', false)
        ->assertSee('\u0022platforms\u0022:[\u0022android\u0022,\u0022ios\u0022]', false);
});

it('lets an administrator choose whom and on which devices the app is offered', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(PushNotificationsPage::class, ['tab' => 'asking'])
        ->assertSeeHtml('data-testid="push-installing"')
        ->set('installMode', 'on')
        ->set('installPlatforms.desktop', false)
        ->call('saveInstalling')
        ->assertHasNoErrors();

    $settings = PushSetting::current();

    expect($settings->install_mode)->toBe(PushMode::On)
        ->and($settings->install_platforms)->toBe(['android', 'ios'])
        ->and(PushSetting::installingFor(null)['platforms'])->toBe(['android', 'ios']);
});

it('hands an iPhone\'s Home Screen app the browser\'s place once, and never its session', function () {
    offerInstalling();
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER)
        ->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->withUnencryptedCookie(MeasurementChoice::NOTICE_COOKIE, '1')
        ->withCookie('locale', 'de');
    $code = $this->withCredentials()->postJson('/app/handover')->assertOk()->json('code');

    expect($code)->toMatch('/\A[A-Za-z0-9_-]{22}\z/')
        ->and(AppHandover::query()->sole()->code_hash)->toBe(hash('sha256', $code))
        ->and(AppHandover::query()->sole()->getRawOriginal('payload'))->not->toContain(INSTALL_BROWSER);

    // Every page this browser draws in the code's half hour names the manifest with it.
    $this->get('/about')->assertSee('/site.webmanifest?handover='.$code, false);

    // The app starts with cookies of its own: none of Safari's.
    $this->defaultCookies = [];
    $this->unencryptedCookies = [];

    $this->get('/?source=app&handover='.$code)
        ->assertRedirect(url('/').'/?source=app')
        ->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER)
        ->assertCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->assertPlainCookie(MeasurementChoice::NOTICE_COOKIE, '1')
        ->assertCookie('locale', 'de');

    $this->get('/?source=app&handover='.$code)
        ->assertRedirect(url('/').'/?source=app')
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));
});

it('plants nothing in a browser with a token of its own or led there by another site, nor for a code out of time', function () {
    offerInstalling();
    $code = $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER)->withCredentials()->postJson('/app/handover')->json('code');
    $this->defaultCookies = [];

    $this->withCookie((string) config('games.visitor_cookie.name'), 'appsowntoken0000000000000000000000000001')
        ->get('/?source=app&handover='.$code)
        ->assertRedirect(url('/').'/?source=app')
        ->assertCookieMissing((string) config('games.visitor_cookie.name'))
        ->assertCookieMissing(MeasurementChoice::MEASUREMENT_COOKIE);
    $this->defaultCookies = [];

    $this->withHeader('Sec-Fetch-Site', 'cross-site')->get('/?source=app&handover='.$code)
        ->assertRedirect(url('/').'/?source=app')
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));

    // Neither took the code: the app's own start still can.
    $this->withHeader('Sec-Fetch-Site', 'none')->get('/?source=app&handover='.$code)
        ->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $this->flushHeaders();

    $late = $this->withCredentials()->postJson('/app/handover')->json('code');
    $this->travel(31)->minutes();
    $this->defaultCookies = [];

    $this->get('/?source=app&handover='.$late)->assertRedirect(url('/').'/?source=app')->assertCookieMissing((string) config('games.visitor_cookie.name'));

    PushSetting::query()->update(['install_mode' => PushMode::Off]);
    Cache::flush();

    expect($this->withCredentials()->postJson('/app/handover')->json('code'))->toBeNull();
});

it('counts the app\'s opens once a person a day, knows who has it, and counts nothing unmeasured', function () {
    $member = User::factory()->create();
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    expect($this->withCredentials()->getJson('/app/installed?platform=ios')->json('installed'))->toBeFalse();

    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertNoContent();
    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertNoContent();
    $this->withCredentials()->postJson('/app/opens', ['platform' => 'pager'])->assertUnprocessable();

    expect(AppOpen::query()->sole()->owner_key)->toBe('b:'.hash('sha256', INSTALL_BROWSER))
        ->and(AppOpen::query()->sole()->platform->value)->toBe('ios')
        ->and($this->withCredentials()->getJson('/app/installed?platform=ios')->json('installed'))->toBeTrue()
        // An app on an iPhone is no app on a computer.
        ->and($this->withCredentials()->getJson('/app/installed?platform=desktop')->json('installed'))->toBeFalse();

    $this->actingAs($member)->withCredentials()->postJson('/app/opens', ['platform' => 'desktop'])->assertNoContent();

    expect(AppOpen::query()->where('owner_key', 'u:'.$member->id)->exists())->toBeTrue();

    AppOpen::query()->delete();
    $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertNoContent();

    expect(AppOpen::query()->count())->toBe(0);
});

it('counts the install offer\'s steps apart from the asking window\'s, only where it is offered', function () {
    $this->postJson('/push/asks', ['offer' => 'install', 'moment' => 'result', 'step' => 'shown'])->assertNoContent();

    expect(PushAsk::query()->count())->toBe(0);

    offerInstalling();
    $this->postJson('/push/asks', ['offer' => 'install', 'moment' => 'result', 'step' => 'allowed'])->assertNoContent();
    $this->postJson('/push/asks', ['offer' => 'push', 'moment' => 'result', 'step' => 'shown'])->assertNoContent();

    expect(PushAsk::query()->sole()->offer)->toBe(PushOffer::Install);
});

it('forgets the app\'s opens after 400 days and spent codes after a day', function () {
    $now = CarbonImmutable::parse('2026-12-12 12:00', 'UTC');
    AppOpen::query()->insert([
        ['day' => '2025-11-01', 'owner_key' => 'b:old', 'platform' => 'ios', 'created_at' => $now],
        ['day' => '2026-12-01', 'owner_key' => 'b:new', 'platform' => 'ios', 'created_at' => $now],
    ]);
    AppHandover::query()->create(['code_hash' => str_repeat('a', 64), 'payload' => [], 'expires_at' => $now->subDays(2), 'created_at' => $now->subDays(2)]);

    expect(app(PurgePushRecordsAction::class)->handle($now))->toBe(2)
        ->and(AppOpen::query()->pluck('owner_key')->all())->toBe(['b:new'])
        ->and(AppHandover::query()->count())->toBe(0);
});

it('refuses to offer the app on no device at all', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(PushNotificationsPage::class, ['tab' => 'asking'])
        ->set('installMode', 'on')
        ->set('installPlatforms', ['android' => false, 'ios' => false, 'desktop' => false])
        ->call('saveInstalling')
        ->assertDispatched('rg-admin-toast', message: 'Choose at least one kind of device, or turn the offer Off.');

    expect(PushSetting::current()->install_mode)->toBe(PushMode::Off);
});

it('forgets the app\'s opens with the account, and with a browser that stops letting the site measure', function () {
    $member = User::factory()->create();
    AppOpen::query()->insert([
        ['day' => '2026-12-12', 'owner_key' => 'u:'.$member->id, 'platform' => 'ios', 'created_at' => now()],
        ['day' => '2026-12-12', 'owner_key' => 'b:'.hash('sha256', INSTALL_BROWSER), 'platform' => 'ios', 'created_at' => now()],
    ]);

    app(ForgetPushBrowserAction::class)->handle(hash('sha256', INSTALL_BROWSER));
    app(AnonymizeUserAccountAction::class)->execute($member);

    expect(AppOpen::query()->count())->toBe(0);
});
