<?php

use App\Actions\Push\IssueAppHandoverAction;
use App\Enums\PushAskMoment;
use App\Enums\PushAskStep;
use App\Enums\PushOffer;
use App\Models\AppHandover;
use App\Models\PushAsk;
use App\Models\PushSubscription;
use Carbon\CarbonImmutable;

/*
 * Notifications in a real browser (docs/architecture/push.md, "Subscriptions"
 * and "Asking"): the Notifications page turns them on through the browser's
 * own question and its push manager, and the site keeps the subscription;
 * turned off, the site ends it. The site's own window asks at a good moment,
 * on the screen whatever its size, and keeps quiet after Not now; the offer
 * to install the site shows the browser's own Install, kept for that moment.
 *
 * A test browser has its notifications denied and no push service, so the
 * question and the push manager are stood in for, before a wire:navigate
 * visit draws the page that uses them.
 */

/**
 * The browser's notification permission and push manager, stood in for on the
 * page as it is: the question answered as $answer, and a subscribe that hands
 * back this subscription.
 *
 * @param  array{endpoint: string, keys: array{p256dh: string, auth: string}}  $subscription
 */
function standInForBrowserPush(mixed $page, array $subscription, string $answer = 'granted'): void
{
    $page->script('(() => {
        const json = '.json_encode($subscription).';
        let permission = "default";
        let current = null;
        const made = { endpoint: json.endpoint, options: {}, toJSON: () => json, unsubscribe: async () => { current = null; return true; } };
        const worker = { pushManager: {
            getSubscription: async () => current,
            subscribe: async (options) => { made.options = options; current = made; return made; },
        } };
        Object.defineProperty(Notification, "permission", { configurable: true, get: () => permission });
        Notification.requestPermission = async () => (permission = '.json_encode($answer).');
        navigator.serviceWorker.register = async () => worker;
        navigator.serviceWorker.getRegistration = async () => worker;
        Object.defineProperty(navigator.serviceWorker, "ready", { configurable: true, get: () => Promise.resolve(worker) });

        return true;
    })()');
}

/** Whether the element is laid out on the page, not hidden by x-show or x-cloak — fixed in place or not. */
function shownOnPage(string $testId): string
{
    return "(() => { const element = document.querySelector('[data-testid=\"{$testId}\"]'); return element !== null && element.getClientRects().length > 0; })()";
}

/**
 * Goes to $path as a wire:navigate link does, keeping what was stood in for,
 * and returns once the new page is drawn. Livewire starts Alpine on the new
 * page before it fires livewire:navigated, so the page's components are
 * listening by then.
 */
function navigateKeepingStandIns(mixed $page, string $path): void
{
    $page->script("() => { window.__rgArrived = false; document.addEventListener('livewire:navigated', () => { window.__rgArrived = true; }, { once: true }); setTimeout(() => window.Livewire.navigate(".json_encode($path).'), 0); return true; }');
    waitForScript($page, 'window.__rgArrived === true && location.pathname === '.json_encode($path));
}

it('turns notifications on from the Notifications page through the browser\'s question, and off again', function () {
    pushReady();
    $subscription = browserPushSubscription('https://fcm.googleapis.com/fcm/send/browser-notifications-page');
    $kept = fn () => PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($subscription['endpoint']))->first();

    $page = visit('/about');
    standInForBrowserPush($page, $subscription);
    navigateKeepingStandIns($page, '/notifications');

    waitForScript($page, shownOnPage('push-settings-turn-on'));
    $page->click('[data-testid="push-settings-turn-on"]');
    waitForScript($page, shownOnPage('push-settings-choices'));

    expect($kept())->not->toBeNull()
        ->and($kept()->gone_at)->toBeNull()
        ->and($kept()->timezone)->toBe('UTC');

    $page->click('[data-testid="push-settings-turn-off"]');
    waitForScript($page, shownOnPage('push-settings-turn-on'));

    expect($kept()->gone_at)->not->toBeNull();

    $page->assertNoJavaScriptErrors();
});

it('keeps notifications off when the browser\'s question is answered no', function () {
    pushReady();
    $subscription = browserPushSubscription('https://fcm.googleapis.com/fcm/send/browser-notifications-refused');

    $page = visit('/about');
    standInForBrowserPush($page, $subscription, 'denied');
    navigateKeepingStandIns($page, '/notifications');

    waitForScript($page, shownOnPage('push-settings-turn-on'));
    $page->click('[data-testid="push-settings-turn-on"]');
    waitForScript($page, "window.Alpine.\$data(document.querySelector('[data-testid=\"push-settings-page\"]')).state", 'blocked');

    expect(PushSubscription::query()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});

/** The votes a person casts in the feed, as the voting component tells the page of each. */
function castVotesOnPage(mixed $page, int $votes): void
{
    $page->script("() => { for (let vote = 0; vote < {$votes}; vote++) { window.dispatchEvent(new CustomEvent('post-voted', { detail: { postId: 0 } })); } return true; }");
}

/** Whether the asking window lies wholly on the screen. */
const PUSH_ASK_ON_SCREEN = <<<'JS'
    (() => {
        const rect = document.querySelector('[data-testid="push-ask"]').getBoundingClientRect();

        return rect.width > 0 && rect.left >= 0 && rect.top >= 0 && rect.right <= window.innerWidth && rect.bottom <= window.innerHeight;
    })()
JS;

/** @return list<string> the steps counted for this moment of this offer, in the order they landed */
function pushAskSteps(PushAskMoment $moment, PushOffer $offer = PushOffer::Push): array
{
    return PushAsk::query()->where('offer', $offer)->where('moment', $moment)->orderBy('id')->pluck('step')->map(fn (PushAskStep $step): string => $step->value)->all();
}

it('asks at the fifth vote, on the screen, and keeps quiet after Not now', function (int $width, int $height) {
    pushReady();

    $page = resizeAndSettle(visit('/about'), $width, $height);
    standInForBrowserPush($page, browserPushSubscription());
    navigateKeepingStandIns($page, '/');

    castVotesOnPage($page, 4);
    proveNothingHappensFor($page, 0.5, 'the window asking before the fifth vote');
    expect($page->script(shownOnPage('push-ask')))->toBeFalse();

    castVotesOnPage($page, 1);
    waitForScript($page, shownOnPage('push-ask'));
    waitForScript($page, PUSH_ASK_ON_SCREEN);

    $page->click('[data-testid="push-ask-not-now"]');
    waitForScript($page, shownOnPage('push-ask'), false);

    // Each step is counted by a request of its own, not waited for: they may land in either order.
    eventually(fn () => expect(pushAskSteps(PushAskMoment::Votes))->toEqualCanonicalizing(['shown', 'dismissed']));

    // Not now keeps quiet for the days an administrator chose — 14 here — not the one day a window shown and left gets.
    expect($page->script("Number(localStorage.getItem('rg.push.quiet-until')) - Date.now()"))->toBeGreaterThan(13 * 86400000);

    // Another visit in the quiet days — its votes counted from none again — and a fifth vote: the window doesn't come.
    $page->script("() => { sessionStorage.removeItem('rg.push.votes'); return true; }");
    navigateKeepingStandIns($page, '/about');
    castVotesOnPage($page, 5);
    proveNothingHappensFor($page, 0.5, 'the window asking again in its quiet days');

    expect($page->script(shownOnPage('push-ask')))->toBeFalse()
        ->and(pushAskSteps(PushAskMoment::Votes))->toEqualCanonicalizing(['shown', 'dismissed']);

    // The quiet days over, the next visit is asked again.
    $page->script("() => { localStorage.setItem('rg.push.quiet-until', String(Date.now() - 1000)); sessionStorage.removeItem('rg.push.votes'); return true; }");
    navigateKeepingStandIns($page, '/');
    castVotesOnPage($page, 5);
    waitForScript($page, shownOnPage('push-ask'));

    $page->assertNoJavaScriptErrors();
})->with([
    'a phone' => [390, 844],
    'a desktop' => [1440, 900],
]);

it('subscribes the browser from the asking window once its question is answered yes', function () {
    pushReady();
    $subscription = browserPushSubscription('https://fcm.googleapis.com/fcm/send/browser-asking-window');

    $page = visit('/about');
    standInForBrowserPush($page, $subscription);
    navigateKeepingStandIns($page, '/');

    castVotesOnPage($page, 5);
    waitForScript($page, shownOnPage('push-ask-notify'));
    $page->click('[data-testid="push-ask-notify"]');

    // Done: it says so, and the buttons are gone.
    waitForScript($page, shownOnPage('push-ask-notify'), false);
    waitForScript($page, shownOnPage('push-ask'));

    expect(PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($subscription['endpoint']))->whereNull('gone_at')->exists())->toBeTrue();
    // Notify me is counted without waiting for it: it may land after the browser's answer.
    eventually(fn () => expect(pushAskSteps(PushAskMoment::Votes))->toEqualCanonicalizing(['shown', 'accepted', 'allowed']));

    $page->assertNoJavaScriptErrors();
});

/** Chrome's own Install made available to the page, as beforeinstallprompt hands it over, answered $outcome when shown. */
function offerBrowserInstall(mixed $page, string $outcome = 'accepted'): void
{
    $page->script('() => {
        const event = new Event("beforeinstallprompt", { cancelable: true });
        event.prompt = () => { window.__rgInstallShown = true; };
        event.userChoice = Promise.resolve({ outcome: '.json_encode($outcome).' });
        window.dispatchEvent(event);
        window.__rgInstallKept = event.defaultPrevented;

        return true;
    }');
}

it('offers the browser\'s own Install at a good moment, on the screen, and holds it back till then', function (int $width, int $height) {
    offerInstalling();

    $page = resizeAndSettle(visit('/'), $width, $height);
    offerBrowserInstall($page);

    // Held back for the site's moment, not shown by the browser as it likes.
    expect($page->script('window.__rgInstallKept'))->toBeTrue();

    castVotesOnPage($page, 5);
    waitForScript($page, shownOnPage('app-install-button'));
    waitForScript($page, str_replace('push-ask', 'app-install', PUSH_ASK_ON_SCREEN));

    $page->click('[data-testid="app-install-button"]');
    waitForScript($page, 'window.__rgInstallShown === true');
    waitForScript($page, shownOnPage('app-install-button'), false);

    // Install and the browser's answer are counted by two requests sent together: they may land in either order.
    eventually(fn () => expect(pushAskSteps(PushAskMoment::Votes, PushOffer::Install))->toEqualCanonicalizing(['shown', 'accepted', 'allowed']));
    expect($page->script("localStorage.getItem('rg.app.installed')"))->toBe('1');

    $page->assertNoJavaScriptErrors();
})->with([
    'a phone' => [390, 844],
    'a desktop' => [1440, 900],
]);

it('offers nothing at a good moment in a browser with no Install to give', function () {
    offerInstalling();

    $page = visit('/');
    castVotesOnPage($page, 5);
    proveNothingHappensFor($page, 0.5, 'the install offer showing with nothing to install');

    expect($page->script(shownOnPage('app-install')))->toBeFalse()
        ->and(PushAsk::query()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});

it('hands no code in from a browser tab: a link passed on goes on to the start address without it', function () {
    offerInstalling();
    $code = app(IssueAppHandoverAction::class)->handle(null, 'phone', ['visitor' => 'handedoverbrowser00000000000000000000001', 'measurement' => null, 'notice' => null, 'locale' => null], CarbonImmutable::now());

    $page = visit('/?source=app&handover='.$code);
    waitForScript($page, "new URLSearchParams(location.search).get('handover') === null && document.querySelector('[data-testid=\"app-handover\"]') === null");

    $page->assertPathIs('/')
        ->assertQueryStringHas('source', 'app')
        ->assertNoJavaScriptErrors();

    expect(AppHandover::query()->sole()->used_at)->toBeNull();
});

it('forgets the push and app reports a browser took on a page that never loaded push.js, when measurement is switched', function () {
    // The cookies page offers neither notifications nor the app: push.js comes there only for a browser with
    // notifications on or running installed, and this one is neither.
    $page = visit(route('pages.cookies'))->assertSee('Cookie');
    $page->script("localStorage.setItem('rg.push.seen', 'today'); localStorage.setItem('rg.app.opened', 'today')");

    expect($page->script("[...document.scripts].some((script) => (script.src ?? '').includes('/push'))"))->toBeFalse();

    $page->script("window.dispatchEvent(new CustomEvent('rg:measurement-changed', { detail: { measuring: false } }))");

    expect($page->script("[localStorage.getItem('rg.push.seen'), localStorage.getItem('rg.app.opened')]"))->toBe([null, null]);
});
