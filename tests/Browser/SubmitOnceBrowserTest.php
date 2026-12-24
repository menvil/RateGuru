<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;

/*
 * A form on its way to the server takes no second press (resources/js/submit-once.js): a double click on "Email me a
 * link" asks for one link, and the person reads the answer to it.
 */

/** Counts each press the page lets through to the server and each it holds, and keeps the page where it is. */
function watchPresses(mixed $page): void
{
    $page->script(<<<'JS'
        () => {
            window.__rgPresses = [];
            window.__rgLater = new Map();
            const later = window.setTimeout.bind(window);
            const never = window.clearTimeout.bind(window);
            let count = 0;
            window.setTimeout = (callback, ms, ...rest) => {
                if (ms < 5000) {
                    return later(callback, ms, ...rest);
                }

                window.__rgLater.set(`held-${++count}`, callback);

                return `held-${count}`;
            };
            window.clearTimeout = (timer) => window.__rgLater.delete(timer) || never(timer);
            window.addEventListener('submit', (event) => {
                window.__rgPresses.push(event.defaultPrevented ? 'held' : 'sent');
                event.preventDefault();
            });

            return true;
        }
    JS);
}

it('sends a form pressed twice once, and takes a press again when the first led nowhere', function (string $wayBack) {
    $page = visit(route('password.request'))->type('[data-testid="forgot-password-email"]', 'forgetful@rateguru.test');
    watchPresses($page);

    $press = "() => { document.querySelector('[data-testid=\"forgot-password-submit\"]').click(); return true; }";
    $page->script($press);
    $page->script($press);

    expect($page->script('window.__rgPresses'))->toBe(['sent', 'held'])
        ->and($page->script("document.querySelector('[data-testid=\"forgot-password-form\"]').getAttribute('aria-busy')"))->toBe('true')
        ->and($page->script("getComputedStyle(document.querySelector('[data-testid=\"forgot-password-submit\"]')).cursor"))->toBe('progress');

    $page->script($wayBack);
    $page->script($press);

    // The last press has its own time to wait: what is left of the first one's would end it early.
    expect($page->script('window.__rgPresses'))->toBe(['sent', 'held', 'sent'])
        ->and($page->script('window.__rgLater.size'))->toBe(1);
})->with([
    'the page never loaded' => ['() => { [...window.__rgLater.values()].forEach((callback) => callback()); return true; }'],
    'the browser brought the page back as it was left' => ["() => { window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })); return true; }"],
    'Livewire brought the page back as it was left' => ["() => { document.dispatchEvent(new CustomEvent('livewire:navigated')); return true; }"],
]);

it('shows a double click the screen of the link sent, and sends one', function () {
    Notification::fake();
    // As the site answers, no sooner than 200 ms (PasswordBroker), so that the second click finds the page still there.
    config(['auth.timebox_duration' => 200_000]);
    User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('password.request'))->type('[data-testid="forgot-password-email"]', 'forgetful@rateguru.test');
    $page->script("() => { window.__rgPageBeforeSubmit = true; const button = document.querySelector('[data-testid=\"forgot-password-submit\"]'); button.click(); window.setTimeout(() => button.click(), 100); return true; }");
    waitForScript($page, 'window.__rgPageBeforeSubmit !== true && document.readyState === "complete"');

    $page->assertVisible('[data-testid="reset-link-sent"]')
        ->assertNotPresent('[data-testid="reset-link-wait"]');
    Notification::assertCount(1);
});

it('takes one press of a button that sends a form standing elsewhere, and shows it on that button', function () {
    User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('login'));
    continueWithEmail($page, 'forgetful@rateguru.test', 'password', 'page');
    watchPresses($page);

    $button = "document.querySelector('[data-testid=\"login-forgot-password\"]')";
    $page->script("() => { {$button}.click(); {$button}.click(); return true; }");

    expect($page->script('window.__rgPresses'))->toBe(['sent', 'held'])
        ->and($page->script("{$button}.form.elements.email.value"))->toBe('forgetful@rateguru.test')
        ->and($page->script("getComputedStyle({$button}).cursor"))->toBe('progress');

    $page->script('() => { [...window.__rgLater.values()].forEach((callback) => callback()); return true; }');
    expect($page->script("{$button}.hasAttribute('aria-busy')"))->toBeFalse();
});
