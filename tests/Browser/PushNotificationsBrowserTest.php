<?php

use App\Models\PushSubscription;

/*
 * Notifications in a real browser (docs/architecture/push.md, "Subscriptions"):
 * the Notifications page turns them on through the browser's own question and
 * its push manager, and the site keeps the subscription; turned off, the site
 * ends it. A test browser has no push service, so the question and the push
 * manager are stood in for — before the page that uses them is drawn, which a
 * wire:navigate visit allows.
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

/** Whether the element is laid out on the page, not hidden by x-show or x-cloak. */
function shownOnPage(string $testId): string
{
    return "(() => { const element = document.querySelector('[data-testid=\"{$testId}\"]'); return element !== null && element.offsetParent !== null; })()";
}

it('turns notifications on from the Notifications page through the browser\'s question, and off again', function () {
    pushReady();
    $subscription = browserPushSubscription('https://fcm.googleapis.com/fcm/send/browser-notifications-page');
    $kept = fn () => PushSubscription::query()->where('endpoint_hash', PushSubscription::hashOf($subscription['endpoint']))->first();

    $page = visit('/about');
    standInForBrowserPush($page, $subscription);
    $page->script("() => { setTimeout(() => window.Livewire.navigate('/notifications'), 0); return true; }");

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
    $page->script("() => { setTimeout(() => window.Livewire.navigate('/notifications'), 0); return true; }");

    waitForScript($page, shownOnPage('push-settings-turn-on'));
    $page->click('[data-testid="push-settings-turn-on"]');
    waitForScript($page, "window.Alpine.\$data(document.querySelector('[data-testid=\"push-settings-page\"]')).state", 'blocked');

    expect(PushSubscription::query()->count())->toBe(0);

    $page->assertNoJavaScriptErrors();
});
