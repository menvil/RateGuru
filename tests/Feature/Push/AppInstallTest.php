<?php

use App\Actions\Privacy\SwitchMeasurementAction;
use App\Actions\Profile\AnonymizeUserAccountAction;
use App\Actions\Push\ForgetPushBrowserAction;
use App\Actions\Push\IssueAppHandoverAction;
use App\Actions\Push\PurgePushRecordsAction;
use App\Actions\Push\RecordAppOpenAction;
use App\Actions\Users\PurgeUnconfirmedAccountAction;
use App\Enums\InstallPlatform;
use App\Enums\PushMode;
use App\Enums\PushOffer;
use App\Enums\UnconfirmedAccountPurgeOutcome;
use App\Filament\Pages\PushNotificationsPage;
use App\Models\AppHandover;
use App\Models\AppOpen;
use App\Models\PushAsk;
use App\Models\PushDelivery;
use App\Models\PushSetting;
use App\Models\User;
use App\Queries\Users\UnconfirmedAccountsQuery;
use App\Support\Privacy\MeasurementChoice;
use App\Support\Privacy\MeasurementSwitchNote;
use App\Support\Push\AppHandoverCode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * Installing the site as an app (docs/architecture/push.md, "Installing the
 * app"): the offer where the administrator turned it on, the hand-over an
 * iPhone's Home Screen app starts with, the app's daily opens and who has it.
 */

const INSTALL_BROWSER = 'installbrowsertoken000000000000000000001';

/** Safari on an iPhone, and the Home Screen app it adds — the app's address names no Safari. */
const IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

const IPHONE_APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148';

/** The Home Screen app's first start: the page its start address draws, then the code that page hands in, running as the app. */
function startInstalledApp(string $code): TestResponse
{
    test()->get('/?source=app&handover='.$code)->assertOk()->assertSeeHtml('data-testid="app-handover"');

    return test()->withoutHeader('Sec-Fetch-Site')->post('/app/handover/take', ['code' => $code]);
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
    $this->withHeader('User-Agent', IPHONE_SAFARI)
        ->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER)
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
    $this->withHeader('User-Agent', IPHONE_APP);

    // The start address draws a page that hands the code in only when it runs as the app; a browser tab goes on without it.
    $this->get('/?source=app&handover='.$code)
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('value="'.$code.'"', false)
        ->assertSee('window.navigator.standalone === true', false)
        ->assertSee('window.location.replace("'.str_replace('/', '\\/', url('/').'/?source=app').'")', false)
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));

    startInstalledApp($code)
        ->assertRedirect('/?source=app')
        ->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER)
        ->assertCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')
        ->assertPlainCookie(MeasurementChoice::NOTICE_COOKIE, '1')
        ->assertCookie('locale', 'de');

    startInstalledApp($code)
        ->assertRedirect('/?source=app')
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));
});

it('plants nothing in a browser with a token of its own or led there by another site, nor for a code out of time', function () {
    offerInstalling();
    $this->withHeader('User-Agent', IPHONE_SAFARI);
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

    // A page of another site handing a code in plants nothing either.
    $this->withHeader('Sec-Fetch-Site', 'cross-site')->post('/app/handover/take', ['code' => $code])
        ->assertRedirect('/?source=app')
        ->assertCookieMissing((string) config('games.visitor_cookie.name'));

    // None took the code: the app's own start still can.
    $this->withHeader('Sec-Fetch-Site', 'none');

    startInstalledApp($code)->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $this->flushHeaders();
    $this->withHeader('User-Agent', IPHONE_SAFARI);

    $late = $this->withCredentials()->postJson('/app/handover')->json('code');
    $this->travel(31)->minutes();
    $this->defaultCookies = [];

    startInstalledApp($late)->assertRedirect('/?source=app')->assertCookieMissing((string) config('games.visitor_cookie.name'));

    PushSetting::query()->update(['install_mode' => PushMode::Off]);
    Cache::flush();

    expect($this->withCredentials()->postJson('/app/handover')->json('code'))->toBeNull();
});

it('makes a code only on an Apple device, and lets only the same kind of device take it', function () {
    offerInstalling();
    $code = fn (string $agent): ?string => $this->withHeader('User-Agent', $agent)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER)->withCredentials()->postJson('/app/handover')->json('code');
    $start = function (string $agent, ?string $code) {
        $this->defaultCookies = [];

        $this->withHeader('User-Agent', $agent);

        return startInstalledApp((string) $code);
    };

    expect($code('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36'))->toBeNull();

    // An iPhone's code, passed on to a computer or an Android phone, plants nothing; the iPhone's app still takes it.
    $phone = $code(IPHONE_SAFARI);
    $start('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36', $phone)->assertCookieMissing((string) config('games.visitor_cookie.name'));
    $start('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36', $phone)->assertCookieMissing((string) config('games.visitor_cookie.name'));
    $start(IPHONE_APP, $phone)->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    // An iPad's Safari calls itself a Mac; its Home Screen app may call itself an iPad.
    $tablet = $code('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15');
    $start(IPHONE_APP, $tablet)->assertCookieMissing((string) config('games.visitor_cookie.name'));
    $start('Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148', $tablet)->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
});

it('lets a code out of time leave the session at the next look', function () {
    $session = app('session.store');
    $now = CarbonImmutable::now();
    AppHandoverCode::remember($session, AppHandoverCode::make(), $now);
    $later = AppHandoverCode::make();
    AppHandoverCode::remember($session, $later, $now->addMinutes(20));

    expect(AppHandoverCode::current($session, $now->addMinutes(AppHandover::MINUTES)->addSecond()))->toBe($later)
        ->and($session->get('app.handover'))->toHaveCount(1)
        ->and(AppHandoverCode::current($session, $now->addMinutes(20 + AppHandover::MINUTES)->addSecond()))->toBeNull()
        ->and($session->has('app.handover'))->toBeFalse();
});

it('takes back the session\'s code once its cookie choices change', function () {
    offerInstalling();
    $this->withHeader('User-Agent', IPHONE_SAFARI)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $code = $this->withCredentials()->postJson('/app/handover')->json('code');

    $this->withCredentials()->postJson('/cookies/measurement', ['measuring' => false])->assertNoContent();

    expect(AppHandover::query()->exists())->toBeFalse();
    $this->get('/about')->assertDontSee('handover='.$code, false);

    // The choice's own cookies stay queued in a test's one application: the app's start is judged without them.
    app('cookie')->flushQueuedCookies();
    $this->defaultCookies = [];
    $this->withHeader('User-Agent', IPHONE_APP);

    startInstalledApp($code)->assertCookieMissing((string) config('games.visitor_cookie.name'));
});

it('counts the app\'s opens once a person a day, knows who has it, and counts nothing unmeasured', function () {
    $member = User::factory()->create();
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    expect($this->withCredentials()->getJson('/app/installed?platform=ios')->json('installed'))->toBeFalse();

    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => true, 'measured' => true]);
    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => true, 'measured' => true]);
    $this->withCredentials()->postJson('/app/opens', ['platform' => 'pager'])->assertUnprocessable();

    expect(AppOpen::query()->sole()->owner_key)->toBe('b:'.hash('sha256', INSTALL_BROWSER))
        ->and(AppOpen::query()->sole()->platform->value)->toBe('ios')
        ->and($this->withCredentials()->getJson('/app/installed?platform=ios')->json('installed'))->toBeTrue()
        // An app on an iPhone is no app on a computer.
        ->and($this->withCredentials()->getJson('/app/installed?platform=desktop')->json('installed'))->toBeFalse();

    $this->actingAs($member)->withCredentials()->postJson('/app/opens', ['platform' => 'desktop'])->assertExactJson(['recorded' => true, 'measured' => true]);

    expect(AppOpen::query()->where('owner_key', 'u:'.$member->id)->exists())->toBeTrue();

    AppOpen::query()->delete();
    // Unrecorded, and said so: the page tells it again once measurement is back on.
    $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => false, 'measured' => false]);

    // A guest with no token yet: measured, but nothing to keep the open by — told again on the next page.
    auth()->logout();
    $this->defaultCookies = [];
    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => false, 'measured' => true]);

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

it('forgets pushes and the app\'s opens after 400 days, and spent codes after a day', function () {
    $now = CarbonImmutable::parse('2026-12-12 12:00', 'UTC');
    AppOpen::query()->insert([
        ['day' => '2025-11-01', 'owner_key' => 'b:old', 'platform' => 'ios', 'created_at' => $now],
        ['day' => '2026-12-01', 'owner_key' => 'b:new', 'platform' => 'ios', 'created_at' => $now],
    ]);
    AppHandover::query()->create(['device' => 'phone', 'code_hash' => str_repeat('a', 64), 'payload' => [], 'expires_at' => $now->subDays(2), 'created_at' => $now->subDays(2)]);
    $old = PushDelivery::factory()->create(['created_at' => $now->subDays(401)]);
    PushDelivery::factory()->create(['created_at' => $now->subDays(30)]);

    expect(app(PurgePushRecordsAction::class)->handle($now))->toBe(3)
        ->and(PushDelivery::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(PushDelivery::query()->count())->toBe(1)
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

it('takes back every code made for the browser once its measurement changes, whichever session asked', function () {
    offerInstalling();
    $this->withHeader('User-Agent', IPHONE_SAFARI)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $first = $this->withCredentials()->postJson('/app/handover')->json('code');
    $second = $this->withCredentials()->postJson('/app/handover')->json('code');
    // Asked for in another session of the same browser: a sign-in or a cleared session since.
    $elsewhere = app(IssueAppHandoverAction::class)->handle(null, 'phone', ['visitor' => INSTALL_BROWSER, 'measurement' => null, 'notice' => null, 'locale' => null], CarbonImmutable::now());

    // The latest names the manifest.
    $this->get('/about')->assertSee('handover='.$second, false);

    $this->withCredentials()->postJson('/cookies/measurement', ['measuring' => false])->assertNoContent();

    expect(AppHandover::query()->exists())->toBeFalse();

    app('cookie')->flushQueuedCookies();
    $this->defaultCookies = [];
    $this->withHeader('User-Agent', IPHONE_APP);

    foreach ([$first, $second, $elsewhere] as $code) {
        startInstalledApp($code)->assertCookieMissing((string) config('games.visitor_cookie.name'))->assertCookieMissing(MeasurementChoice::MEASUREMENT_COOKIE);
    }
});

it('takes back every code a browser without a token asked for once its measurement changes', function () {
    offerInstalling();
    $this->withHeader('User-Agent', IPHONE_SAFARI)->withCookie('locale', 'de');
    $codes = [$this->withCredentials()->postJson('/app/handover')->json('code'), $this->withCredentials()->postJson('/app/handover')->json('code')];

    expect(AppHandover::query()->count())->toBe(2);

    $this->withCredentials()->postJson('/cookies/measurement', ['measuring' => false])->assertNoContent();

    expect(AppHandover::query()->exists())->toBeFalse();

    app('cookie')->flushQueuedCookies();
    $this->defaultCookies = [];
    $this->withHeader('User-Agent', IPHONE_APP);

    foreach ($codes as $code) {
        startInstalledApp($code)->assertCookieMissing('locale');
    }
});

it('makes no code from a request that carries the measurement choice the browser has just changed', function () {
    offerInstalling();
    $this->withHeader('User-Agent', IPHONE_SAFARI)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    $this->withCredentials()->postJson('/cookies/measurement', ['measuring' => false])->assertNoContent();

    // On its way while the switch was saved: it still carries measurement on.
    app('cookie')->flushQueuedCookies();

    expect($this->withCredentials()->postJson('/app/handover')->assertOk()->json('code'))->toBeNull()
        ->and(AppHandover::query()->exists())->toBeFalse();

    // Asked for with the choice the browser holds now, it is made — carrying it.
    $code = $this->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off')->withCredentials()->postJson('/app/handover')->json('code');

    expect($code)->not->toBeNull();

    $this->defaultCookies = [];
    $this->withHeader('User-Agent', IPHONE_APP);
    $taken = startInstalledApp($code)->assertCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off');

    expect($taken->getCookie((string) config('games.visitor_cookie.name'))->getExpiresTime())->toBe(0);

    // The note outlives only a request on its way: a switch the browser never heard back about blocks no code for long.
    $this->travel(MeasurementSwitchNote::SECONDS + 1)->seconds();
    $this->defaultCookies = [];
    $this->withHeader('User-Agent', IPHONE_SAFARI)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    expect($this->withCredentials()->postJson('/app/handover')->json('code'))->not->toBeNull();
});

it('keeps the app\'s own measurement opt-out when it takes a code made with measurement on', function () {
    offerInstalling();
    $this->withHeader('User-Agent', IPHONE_SAFARI)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $code = $this->withCredentials()->postJson('/app/handover')->json('code');

    $this->defaultCookies = [];
    $this->withHeader('User-Agent', IPHONE_APP)->withCookie(MeasurementChoice::MEASUREMENT_COOKIE, 'off');
    $taken = startInstalledApp($code)->assertCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    // The token for the app's session alone, as a browser that turned measurement off keeps it.
    expect($taken->getCookie((string) config('games.visitor_cookie.name'))->getExpiresTime())->toBe(0);
});

it('offers to install the site only with a moment to offer it at, leaving the browser\'s own Install alone otherwise', function () {
    offerInstalling();
    PushSetting::query()->findOrFail(1)->forceFill(['ask_moments' => []])->save();
    Cache::flush();

    expect(PushSetting::installingFor(null))->toBeNull();

    $this->get('/about')->assertOk()->assertDontSee('data-testid="app-install"', false);
});

it('records no open for an account being deleted, and none stays for a purged account', function () {
    $deleted = User::factory()->create();
    app(AnonymizeUserAccountAction::class)->execute($deleted);

    expect(app(RecordAppOpenAction::class)->handle((int) $deleted->id, null, InstallPlatform::Iphone, CarbonImmutable::now()))->toBeFalse()
        ->and(app(RecordAppOpenAction::class)->handle(999999, null, InstallPlatform::Iphone, CarbonImmutable::now()))->toBeFalse()
        ->and(AppOpen::query()->exists())->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00'));
    $unconfirmed = User::factory()->unverified()->create();

    expect(app(RecordAppOpenAction::class)->handle((int) $unconfirmed->id, null, InstallPlatform::Iphone, CarbonImmutable::now()))->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00'));

    expect(app(PurgeUnconfirmedAccountAction::class)->handle((int) $unconfirmed->id, UnconfirmedAccountsQuery::cutoff()))->toBe(UnconfirmedAccountPurgeOutcome::Purged)
        ->and(AppOpen::query()->exists())->toBeFalse();
});

it('records no open sent with the cookies from before measurement was turned off, and tells one again once it is back on', function () {
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])->assertNoContent();
    // On its way while the switch was saved: it still carries measurement on.
    app('cookie')->flushQueuedCookies();

    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => false, 'measured' => true]);

    expect(AppOpen::query()->exists())->toBeFalse();

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => true])->assertNoContent();
    app('cookie')->flushQueuedCookies();

    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => true, 'measured' => true]);

    expect(AppOpen::query()->sole()->owner_key)->toBe('b:'.hash('sha256', INSTALL_BROWSER));
});

it('records no member\'s open sent with the cookies from before measurement was turned off, and writes one only under the switch\'s lock', function () {
    $member = User::factory()->create();
    $this->actingAs($member)->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $hash = hash('sha256', INSTALL_BROWSER);
    $held = [];

    // The account's open is written while another request can't take the browser's switch lock.
    DB::listen(function (QueryExecuted $query) use ($hash, &$held): void {
        if (preg_match('/^insert\W+(?:(?:or\W+)?ignore\W+)?(?:into\W+)?app_opens\b/i', $query->sql) === 1) {
            $lock = Cache::lock('measurement-switch:'.$hash.':lock', 10);
            $free = $lock->get();

            if ($free) {
                $lock->release();
            }

            $held[] = ! $free;
        }
    });

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])->assertNoContent();
    // On its way while the switch was saved: it still carries measurement on.
    app('cookie')->flushQueuedCookies();

    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => false, 'measured' => true]);

    expect(AppOpen::query()->exists())->toBeFalse()
        ->and($held)->toBe([]);

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => true])->assertNoContent();
    app('cookie')->flushQueuedCookies();

    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => true, 'measured' => true]);

    expect(AppOpen::query()->sole()->owner_key)->toBe('u:'.$member->id)
        ->and($held)->toBe([true]);
});

it('leaves a member\'s open told before the switch alone, and records one for a browser without a token', function () {
    $member = User::factory()->create();
    $hash = hash('sha256', INSTALL_BROWSER);

    expect(app(RecordAppOpenAction::class)->handle((int) $member->id, $hash, InstallPlatform::Iphone, CarbonImmutable::now()))->toBeTrue();

    app(SwitchMeasurementAction::class)->handle($hash, false, app('session.store'), CarbonImmutable::now());

    // The switch leaves the account's opens alone, and a late request from before it writes nothing.
    expect(app(RecordAppOpenAction::class)->handle((int) $member->id, $hash, InstallPlatform::Android, CarbonImmutable::now()))->toBeFalse()
        ->and(AppOpen::query()->get(['owner_key', 'platform'])->map(fn (AppOpen $open): array => [$open->owner_key, $open->platform->value])->all())->toBe([['u:'.$member->id, InstallPlatform::Iphone->value]]);

    // A browser with no token has no switch note to look at.
    expect(app(RecordAppOpenAction::class)->handle((int) $member->id, null, InstallPlatform::Android, CarbonImmutable::now()))->toBeTrue()
        ->and(AppOpen::query()->count())->toBe(2);
});

it('notes the switch for longer than php-fpm lets a request on its way run', function () {
    // Staging's pool, and the production pool the services installer writes.
    $pools = [...glob(base_path('infrastructure/config/php-fpm/*.conf')), base_path('infrastructure/scripts/install-bootstrap-services')];

    foreach ($pools as $pool) {
        preg_match_all('/request_terminate_timeout\s*=\s*(\d+)s?\b/', (string) file_get_contents($pool), $deadlines);

        expect($deadlines[1])->not->toBeEmpty("{$pool} names no request deadline");

        foreach ($deadlines[1] as $deadline) {
            expect(MeasurementSwitchNote::SECONDS)->toBeGreaterThan((int) $deadline * 2);
        }
    }
});

it('keeps an open written after measurement went back on, when a look from before the turn comes late', function () {
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $hash = hash('sha256', INSTALL_BROWSER);

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])->assertNoContent();
    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => true])->assertNoContent();
    app('cookie')->flushQueuedCookies();
    $this->withCredentials()->postJson('/app/opens', ['platform' => 'ios'])->assertExactJson(['recorded' => true, 'measured' => true]);

    // A request written down before the turn back on looks at the note only now: the open after the turn stays.
    expect(app(ForgetPushBrowserAction::class)->ifTurnedOff($hash))->toBeFalse()
        ->and(AppOpen::query()->where('owner_key', 'b:'.$hash)->exists())->toBeTrue();
});

it('forgets a browser only under its switch lock, from the switch and from a late look at its note', function () {
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    $hash = hash('sha256', INSTALL_BROWSER);
    $held = [];

    // Each statement that forgets the browser runs while another request can't take its switch lock.
    DB::listen(function (QueryExecuted $query) use ($hash, &$held): void {
        if (preg_match('/^(update\W+push_subscriptions|delete from\W+app_opens)\b/i', $query->sql) === 1) {
            $lock = Cache::lock('measurement-switch:'.$hash.':lock', 10);
            $free = $lock->get();

            if ($free) {
                $lock->release();
            }

            $held[] = ! $free;
        }
    });

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])->assertNoContent();

    expect(app(ForgetPushBrowserAction::class)->ifTurnedOff($hash))->toBeTrue()
        ->and($held)->toHaveCount(4)
        ->and(array_unique($held))->toBe([true]);
});

it('says an open was not recorded when the switch turned off and on again forgot it meanwhile', function () {
    $hash = hash('sha256', INSTALL_BROWSER);
    $turned = false;

    // Right after this request writes its open, the browser turns measurement off and on again in another tab.
    DB::listen(function (QueryExecuted $query) use ($hash, &$turned): void {
        if (! $turned && preg_match('/^insert\W+(?:(?:or\W+)?ignore\W+)?(?:into\W+)?app_opens\b/i', $query->sql) === 1) {
            $turned = true;
            app(SwitchMeasurementAction::class)->handle($hash, false, app('session.store'), CarbonImmutable::now());
            app(SwitchMeasurementAction::class)->handle($hash, true, app('session.store'), CarbonImmutable::now());
        }
    });

    expect(app(RecordAppOpenAction::class)->handle(null, $hash, InstallPlatform::Iphone, CarbonImmutable::now()))->toBeFalse()
        ->and($turned)->toBeTrue()
        ->and(AppOpen::query()->exists())->toBeFalse();
});

it('turns no switch and changes no cookie while the browser\'s switch lock can\'t be taken', function () {
    $this->withCookie((string) config('games.visitor_cookie.name'), INSTALL_BROWSER);
    AppOpen::query()->insert(['day' => '2026-12-12', 'owner_key' => 'b:'.hash('sha256', INSTALL_BROWSER), 'platform' => 'ios', 'created_at' => now()]);
    $held = Mockery::mock(Lock::class);
    $held->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->with(Mockery::pattern('/^measurement-switch:/'), Mockery::any())->andReturn($held);

    $this->withCredentials()->postJson(route('pages.cookies.measurement'), ['measuring' => false])
        ->assertServerError()
        ->assertCookieMissing(MeasurementChoice::MEASUREMENT_COOKIE);

    expect(AppOpen::query()->count())->toBe(1);
});
