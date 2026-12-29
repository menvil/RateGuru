<?php

use App\Models\Comment;
use App\Models\CommentVote;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingVote;
use App\Models\SocialAccount;
use App\Models\User;
use Database\Seeders\DefaultRatingConfigurationSeeder;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Browser\Support\MobileViewports;

use function Pest\Laravel\assertAuthenticated;
use function Pest\Laravel\assertGuest;

/*
 * The authentication modal as a person meets it: opened from the header, the
 * guest upload button or a guest's vote, on its sign-in screen — the email
 * first, then the password or the rest of a new account — switched to the
 * reset-link request and back, closed again, and brought back by the server
 * after a failed submission.
 */

const AUTH_MODAL = '[data-testid="auth-modal"]';
const SIGN_IN_PANEL = '[data-testid="auth-modal-sign-in-panel"]';
const FORGOT_PASSWORD_PANEL = '[data-testid="auth-modal-forgot-password-panel"]';

/** Whether the dialog is on screen, as one expression a test can wait for. */
const AUTH_MODAL_SHOWN = 'getComputedStyle(document.querySelector(\'[data-testid="auth-modal"]\')).display !== "none"';

/** Whether the dialog says that a link was sent, and whether it says when another can be. */
const RESET_LINK_SENT = '!! document.querySelector(\'[data-testid="auth-modal-reset-link-sent"]\')?.getClientRects().length';
const RESET_LINK_WAIT = '!! document.querySelector(\'[data-testid="auth-modal-reset-link-wait"]\')?.getClientRects().length';

/**
 * Holds back the answers to requests for a link, in the order of the requests, each until window.__rgHeld.shift()(), and
 * counts the requests and the answers that are in.
 */
const HOLD_THE_ANSWERS = '() => { const ask = window.fetch.bind(window); window.__rgAsked = window.__rgAnswered = 0; window.__rgHeld = []; window.fetch = async (...request) => { if (! String(request[0]).endsWith("/forgot-password")) { return ask(...request); } window.__rgAsked++; const held = new Promise((go) => window.__rgHeld.push(go)); const answer = await ask(...request); window.__rgAnswered++; await held; return answer; }; return true; }';

/** The vertical position of an element inside one of the modal's panels. */
function topOf(string $panel, string $testId): string
{
    return "document.querySelector('{$panel} [data-testid=\"{$testId}\"]').getBoundingClientRect().top";
}

it('opens the sign-in screen from the header, with the providers above the email', function () {
    $page = visit(route('feed'))
        ->assertMissing(AUTH_MODAL)
        ->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL)
        ->assertVisible('[data-testid="modal-email-step"]')
        ->assertMissing('[data-testid="auth-modal-login-form"]')
        ->assertMissing('[data-testid="auth-modal-register-form"]')
        ->assertVisible('[data-testid="auth-modal-title-login"]')
        ->assertSeeIn(SIGN_IN_PANEL, 'Continue with Google')
        ->assertSeeIn(SIGN_IN_PANEL, 'Continue with Facebook')
        ->assertNotPresent(SIGN_IN_PANEL.' [data-testid="auth-switch-to-register"]')
        ->assertPathIs('/');

    $google = $page->script(topOf(SIGN_IN_PANEL, 'social-google'));
    $facebook = $page->script(topOf(SIGN_IN_PANEL, 'social-facebook'));
    $email = $page->script(topOf(SIGN_IN_PANEL, 'modal-email-first-email'));
    $continue = $page->script(topOf(SIGN_IN_PANEL, 'modal-email-first-continue'));

    expect($google)->toBeLessThan($facebook)
        ->and($facebook)->toBeLessThan($email)
        ->and($email)->toBeLessThan($continue);
});

it('goes on from the email to the password or a new account without navigating, reloading or closing', function () {
    User::factory()->create(['email' => 'known@rateguru.test']);

    $page = visit(route('feed', ['sort' => 'top']))
        ->click('[data-testid="header-login-link"]')
        ->assertVisible('[data-testid="modal-email-step"]');

    // A value on window survives only as long as the document does.
    $page->script('window.__rgSameDocument = "yes"');

    continueWithEmail($page, 'known@rateguru.test', 'password')
        ->assertVisible('[data-testid="auth-modal-login-form"]')
        ->assertMissing('[data-testid="auth-modal-register-form"]')
        ->assertVisible('[data-testid="auth-modal-title-login"]')
        ->assertSeeIn('[data-testid="modal-email-first-shown"]', 'known@rateguru.test')
        ->click('[data-testid="modal-email-first-change"]')
        ->assertVisible('[data-testid="modal-email-step"]');

    // An address typed in capitals is the lower-case one a sign-up keeps.
    continueWithEmail($page, 'Someone.New@RateGuru.test', 'register')
        ->assertVisible('[data-testid="auth-modal-register-form"]')
        ->assertMissing('[data-testid="auth-modal-login-form"]')
        ->assertVisible('[data-testid="auth-modal-title-register"]')
        ->assertScript('document.querySelector(\'[data-testid="auth-modal-register-email"]\').value', 'someone.new@rateguru.test')
        ->assertPathIs('/')
        ->assertQueryStringHas('sort', 'top')
        ->assertScript('window.__rgSameDocument', 'yes');
});

it('asks for a reset link in the same dialog, with the address typed so far, and goes back to the sign-in screen', function () {
    SocialAccount::factory()->facebook()->create();
    switchSignInProviders(['facebook' => false]);

    $page = visit(route('feed', ['sort' => 'top']))
        ->click('[data-testid="header-login-link"]')
        ->type('[data-testid="modal-email-first-email"]', 'forgetful@rateguru.test');

    // A value on window survives only as long as the document does.
    $page->script('window.__rgSameDocument = "yes"');

    // A busy machine draws the next frame late, and Alpine shows a panel only then: the focus still lands.
    $page->script('(() => { const later = window.requestAnimationFrame.bind(window); window.requestAnimationFrame = (callback) => window.setTimeout(() => later(callback), 300); })()');

    $page->click(SIGN_IN_PANEL.' [data-testid="social-unavailable-set-password"]')
        ->assertVisible(AUTH_MODAL)
        ->assertVisible('[data-testid="auth-modal-forgot-password-form"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'forgetful@rateguru.test')
        ->assertMissing('[data-testid="modal-email-step"]')
        ->assertVisible('[data-testid="auth-modal-title-forgot-password"]')
        ->assertNotPresent(FORGOT_PASSWORD_PANEL.' [data-testid="social-buttons"]');

    waitForScript($page, 'document.activeElement.id', 'modal-forgot-password-email');

    $page->click(FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]')
        ->assertVisible('[data-testid="modal-email-step"]')
        ->assertMissing('[data-testid="auth-modal-forgot-password-form"]')
        ->assertPathIs('/')
        ->assertQueryStringHas('sort', 'top')
        ->assertScript('window.__rgSameDocument', 'yes');

    waitForScript($page, 'document.activeElement.id', 'modal-email-first');

    // The address put right there is the one the form has the next time.
    $page->type('[data-testid="modal-email-first-email"]', 'remembered@rateguru.test')
        ->click(SIGN_IN_PANEL.' [data-testid="social-unavailable-set-password"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'remembered@rateguru.test');

    // One typed into the form itself stays; a field left empty takes the sign-in screen's again.
    foreach (['another@rateguru.test' => 'another@rateguru.test', '' => 'remembered@rateguru.test'] as $typed => $kept) {
        $page->type('[data-testid="auth-modal-forgot-password-email"]', $typed)
            ->click(FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]')
            ->click(SIGN_IN_PANEL.' [data-testid="social-unavailable-set-password"]')
            ->assertValue('[data-testid="auth-modal-forgot-password-email"]', $kept);
    }

    // One with no account is refused under the field, which has the focus to put it right.
    pressAndStayOnThePage($page, '[data-testid="auth-modal-forgot-password-submit"]', 'document.querySelector(\'[data-testid="auth-modal-forgot-password-form"] [role="alert"]\')?.textContent.trim() === "We can\'t find an account with that email address."')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'remembered@rateguru.test')
        ->assertScript('document.activeElement.id', 'modal-forgot-password-email')
        ->assertScript('document.querySelector(\'[data-testid="auth-modal-forgot-password-form"]\').hasAttribute("aria-busy")', false)
        ->click(FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]')
        ->type('[data-testid="modal-email-first-email"]', 'forgetful@rateguru.test')
        ->click(SIGN_IN_PANEL.' [data-testid="social-unavailable-set-password"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'forgetful@rateguru.test')
        ->assertScript('document.querySelectorAll(\'[data-testid="auth-modal-forgot-password-form"] [role="alert"]\').length', 0);
});

it('offers to set a password once, in the step of an account whose provider is switched off', function () {
    $user = User::factory()->withoutPassword()->create(['email' => 'social.only@rateguru.test']);
    SocialAccount::factory()->facebook()->for($user)->create();
    switchSignInProviders(['facebook' => false]);

    $page = visit(route('login'))->assertVisible('[data-testid="social-unavailable-notice"]');

    continueWithEmail($page, 'social.only@rateguru.test', 'provider', 'page')
        ->assertVisible('[data-testid="page-email-first-set-password"]')
        ->assertMissing('[data-testid="social-unavailable-notice"]')
        ->click('[data-testid="page-email-first-change"]')
        ->assertVisible('[data-testid="social-unavailable-notice"]');
});

it('names the provider an account without a password signs in with, and emails the link to set one at a press', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'social.only@rateguru.test', 'password' => null]);
    SocialAccount::factory()->google()->for($user)->create();

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');

    continueWithEmail($page, 'social.only@rateguru.test', 'provider')
        ->assertSeeIn('[data-testid="modal-email-first-provider"]', 'For this email, log in with Google.')
        ->assertMissing('[data-testid="auth-modal-login-form"]')
        ->assertMissing('[data-testid="auth-modal-register-form"]');

    // The words take the focus, to be read out: on the link it would draw a ring around it nobody asked for.
    waitForScript($page, 'document.activeElement.dataset.testid', 'modal-email-first-provider-lines');
    expect($page->script('getComputedStyle(document.activeElement).outlineStyle'))->toBe('none');

    pressAndStayOnThePage($page, '[data-testid="modal-email-first-set-password"]', RESET_LINK_SENT)
        ->assertSeeIn('[data-testid="auth-modal-title-forgot-password"]', 'Set a password')
        ->assertSeeIn('[data-testid="auth-modal-reset-link-sent"]', 'We sent a link to social.only@rateguru.test so you can set your password.')
        ->assertMissing('[data-testid="auth-modal-forgot-password-form"]');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
    waitForScript($page, 'document.activeElement.getAttribute("role")', 'status');

    // Back where the person was, for the same address.
    $page->click(FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]')
        ->assertVisible('[data-testid="modal-email-first-provider"]')
        ->assertSeeIn('[data-testid="modal-email-first-shown"]', 'social.only@rateguru.test');
});

it('asks for one link at a double press, and leaves a person who has moved on meanwhile where they are', function (string $movedOn, string $answer) {
    Notification::fake();
    User::factory()->create(['email' => 'forgetful@rateguru.test']);
    $forgot = '[data-testid="auth-modal-login-forgot-password"]';

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');
    continueWithEmail($page, 'forgetful@rateguru.test', 'password')->assertVisible($forgot);

    $page->script(HOLD_THE_ANSWERS);
    $button = "document.querySelector('{$forgot}')";
    $page->script("() => { {$button}.click(); {$button}.click(); return true; }");
    waitForScript($page, 'window.__rgAnswered', 1);
    expect($page->script("{$button}.getAttribute('aria-busy')"))->toBe('true');

    if ($movedOn === 'puts the address right') {
        $page->click('[data-testid="modal-email-first-change"]')
            ->type('[data-testid="modal-email-first-email"]', 'another@rateguru.test');
    } else {
        $page->click(AUTH_MODAL.' [data-testid="modal-close"]');
        waitForScript($page, AUTH_MODAL_SHOWN, false);
    }

    if ($movedOn === 'comes back to the same screen') {
        $page->click('[data-testid="header-login-link"]');
        continueWithEmail($page, 'forgetful@rateguru.test', 'password')->assertVisible($forgot);
    }

    $page->script('() => { window.__rgSameDocument = true; window.__rgHeld.shift()('.($answer === 'lost' ? 'Promise.reject(new TypeError("Failed to fetch"))' : '').'); return true; }');
    waitForScript($page, "{$button}.hasAttribute('aria-busy')", false);

    // The dialog draws within a frame or two of the answer, and a new page would be on its way by then.
    proveNothingHappensFor($page, 0.5, 'the dialog on the screen of the link sent, or a new page');
    expect($page->script('window.__rgSameDocument === true'))->toBeTrue()
        ->and($page->script(RESET_LINK_SENT))->toBeFalse()
        ->and($page->script(AUTH_MODAL_SHOWN))->toBe($movedOn !== 'closes the dialog')
        ->and($page->script('document.querySelector(\'[data-testid="modal-email-first-email"]\').value'))->toBe($movedOn === 'puts the address right' ? 'another@rateguru.test' : 'forgetful@rateguru.test')
        ->and($page->script('window.__rgAsked'))->toBe(1);
    Notification::assertCount(1);
})->with(['closes the dialog', 'puts the address right', 'comes back to the same screen'])->with(['came', 'lost']);

it('keeps the address typed into the reset form while the answer about another was on its way', function (string $asked) {
    Notification::fake();
    User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('feed'));
    $page->script("() => { window.dispatchEvent(new CustomEvent('open-auth-modal', { detail: { mode: 'forgot-password' } })); return true; }");
    $page->script(HOLD_THE_ANSWERS);
    $page->type('[data-testid="auth-modal-forgot-password-email"]', $asked)
        ->click('[data-testid="auth-modal-forgot-password-submit"]');
    waitForScript($page, 'window.__rgAnswered', 1);

    $page->type('[data-testid="auth-modal-forgot-password-email"]', 'another@rateguru.test');
    $page->script('() => { window.__rgHeld.shift()(); return true; }');
    waitForScript($page, 'document.querySelector(\'[data-testid="auth-modal-forgot-password-form"]\').hasAttribute("aria-busy")', false);

    // The dialog draws within a frame or two of the answer.
    proveNothingHappensFor($page, 0.5, 'the screen of the link sent, or a refusal of the other address')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'another@rateguru.test')
        ->assertScript("document.querySelectorAll('".FORGOT_PASSWORD_PANEL." [data-server-error]').length", 0);
})->with(['one with an account' => 'forgetful@rateguru.test', 'one without' => 'nobody@rateguru.test']);

it('waits for the answer to the last request of a form sent again after a long wait', function () {
    Notification::fake();
    User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');
    continueWithEmail($page, 'forgetful@rateguru.test', 'password')->assertVisible('[data-testid="auth-modal-login-forgot-password"]');
    $page->script(HOLD_THE_ANSWERS);

    // Let go of in between, as after its ten seconds.
    $press = 'document.querySelector(\'[data-testid="auth-modal-login-forgot-password"]\').click();';
    $page->script("() => { {$press} document.dispatchEvent(new CustomEvent('livewire:navigated')); {$press} return true; }");
    waitForScript($page, 'window.__rgAnswered', 2);

    $page->script('() => { window.__rgHeld.shift()(); return true; }');
    // The first answer would have been taken within a frame or two.
    proveNothingHappensFor($page, 0.5, 'the screen of the link sent, or the button let go of')
        ->assertScript('document.querySelector(\'[data-testid="auth-modal-login-forgot-password"]\').getAttribute("aria-busy")', 'true');

    $page->script('() => { window.__rgHeld.shift()(); return true; }');
    waitForScript($page, RESET_LINK_SENT);
});

it('says when another link can be asked for to a person who comes back for one, and has the form ready for another address', function () {
    Notification::fake();
    User::factory()->create(['email' => 'forgetful@rateguru.test']);
    User::factory()->create(['email' => 'remembered@rateguru.test']);
    SocialAccount::factory()->facebook()->create();
    switchSignInProviders(['facebook' => false]);
    $forgot = SIGN_IN_PANEL.' [data-testid="auth-modal-login-forgot-password"]';
    $back = FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]';

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');
    continueWithEmail($page, 'forgetful@rateguru.test', 'password');
    pressAndStayOnThePage($page, $forgot, RESET_LINK_SENT)->assertMissing('[data-testid="auth-modal-reset-link-wait"]')->click($back);
    pressAndStayOnThePage($page, $forgot, RESET_LINK_WAIT)->assertVisible('[data-testid="auth-modal-reset-link-sent"]')->click($back);

    // Another address typed since: the link sent to the first is no answer for it.
    $page->click('[data-testid="modal-email-first-change"]')
        ->type('[data-testid="modal-email-first-email"]', 'remembered@rateguru.test')
        ->click(SIGN_IN_PANEL.' [data-testid="social-unavailable-set-password"]')
        ->assertVisible('[data-testid="auth-modal-forgot-password-form"]')
        ->assertMissing('[data-testid="auth-modal-reset-link-sent"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'remembered@rateguru.test');
    waitForScript($page, 'document.activeElement.id', 'modal-forgot-password-email');
});

it('sends the link with the page itself when its own request gets no answer, still for setting a password', function () {
    Notification::fake();
    $user = User::factory()->withoutPassword()->create(['email' => 'social.only@rateguru.test']);
    SocialAccount::factory()->google()->for($user)->create();

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');
    continueWithEmail($page, 'social.only@rateguru.test', 'provider');
    $page->script('() => { window.fetch = () => Promise.reject(new TypeError("Failed to fetch")); return true; }');

    submitAndWaitForNewPage($page, '[data-testid="modal-email-first-set-password"]')
        ->assertSeeIn('[data-testid="auth-modal-reset-link-sent"]', 'We sent a link to social.only@rateguru.test so you can set your password.');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('says where the reset link went without asking for the email again, and lets it be put right', function () {
    Notification::fake();
    User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');

    continueWithEmail($page, 'forgetful@rateguru.test', 'password');

    pressAndStayOnThePage($page, SIGN_IN_PANEL.' [data-testid="auth-modal-login-forgot-password"]', RESET_LINK_SENT)
        ->assertVisible('[data-testid="auth-modal-reset-link-sent"]')
        ->assertSeeIn('[data-testid="auth-modal-reset-link-email"]', 'forgetful@rateguru.test')
        // The question for the email, and its field, are out of sight.
        ->assertMissing('[data-testid="auth-modal-forgot-password-form"]');

    // Asked for again at once: the same screen, with when another can be asked for.
    pressAndStayOnThePage($page, '[data-testid="auth-modal-reset-link-resend"]', RESET_LINK_WAIT)
        ->assertVisible('[data-testid="auth-modal-reset-link-sent"]')
        ->assertSeeIn('[data-testid="auth-modal-reset-link-wait"]', 'You can request a new link in 1 min.')
        ->click('[data-testid="auth-modal-reset-link-change"]')
        ->assertVisible('[data-testid="auth-modal-forgot-password-form"]')
        ->assertMissing('[data-testid="auth-modal-reset-link-sent"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', 'forgetful@rateguru.test');

    waitForScript($page, 'document.activeElement.id', 'modal-forgot-password-email');

    // One refused there, and the first put back in one go, as a paste does: the words were of the other.
    $refusals = "document.querySelectorAll('".FORGOT_PASSWORD_PANEL." [data-server-error]').length";
    $page->type('[data-testid="auth-modal-forgot-password-email"]', 'nobody@rateguru.test');
    pressAndStayOnThePage($page, '[data-testid="auth-modal-forgot-password-submit"]', "document.querySelector('[data-testid=\"auth-modal-forgot-password-form\"] [data-server-error]') !== null")
        ->type('[data-testid="auth-modal-forgot-password-email"]', 'forgetful@rateguru.test')
        ->assertScript($refusals.' - document.querySelectorAll(\'[data-testid="auth-modal-reset-link-wait"]\').length', 0);
});

it('emails the reset link from the email step as well, before Continue, once the field has an address', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');
    // The requests for a link, counted as they are made; and Continue, left without an answer while offline.
    $page->script('(() => { const ask = window.fetch.bind(window); window.__rgLinkAsks = 0; window.__rgOffline = false; window.fetch = (...request) => { const to = String(request[0]); if (to.endsWith("/forgot-password")) { window.__rgLinkAsks++; } if (window.__rgOffline && to === document.querySelector(\'[data-testid="modal-email-step"]\').dataset.emailStepUrl) { return Promise.reject(new TypeError("offline")); } return ask(...request); }; })()');

    // Not an address yet: the field says so, and nothing is asked for.
    $page->type('[data-testid="modal-email-first-email"]', 'forgetful');
    $page->click(SIGN_IN_PANEL.' [data-testid="modal-email-first-forgot-password"]')
        ->assertVisible('[data-testid="modal-email-step"]')
        ->assertMissing('[data-testid="auth-modal-reset-link-sent"]')
        ->assertScript('document.querySelector(\'[data-testid="modal-email-first-email"]\').validity.typeMismatch', true)
        ->assertScript('window.__rgLinkAsks', 0);
    Notification::assertNothingSent();

    // A Continue that went wrong says so; the link asked for next is another thing, and its words take their place.
    $page->type('[data-testid="modal-email-first-email"]', 'nobody@rateguru.test');
    $page->script('window.__rgOffline = true');
    $page->click(SIGN_IN_PANEL.' [data-testid="modal-email-first-continue"]');
    waitForScript($page, 'document.querySelector(\'[data-testid="modal-email-first-error"]\').checkVisibility()');
    $page->script('window.__rgOffline = false');

    // An address with no account is refused under the field, in place: the page under the dialog stays.
    $refusal = "document.querySelector('[data-testid=\"modal-email-step\"] [data-server-error]')?.textContent.trim()";

    pressAndStayOnThePage($page, SIGN_IN_PANEL.' [data-testid="modal-email-first-forgot-password"]', $refusal.' === "We can\'t find an account with that email address."')
        ->assertVisible('[data-testid="modal-email-step"]')
        ->assertScript('document.querySelector(\'[data-testid="modal-email-first-error"]\').checkVisibility()', false)
        ->assertScript('document.activeElement.id', 'modal-email-first');

    // Put right, the words go, and the link goes to the address with an account.
    $page->type('[data-testid="modal-email-first-email"]', 'forgetful@rateguru.test')
        ->assertScript("document.querySelectorAll('[data-testid=\"modal-email-step\"] [data-server-error]').length", 0);

    pressAndStayOnThePage($page, SIGN_IN_PANEL.' [data-testid="modal-email-first-forgot-password"]', RESET_LINK_SENT)
        ->assertSeeIn('[data-testid="auth-modal-reset-link-email"]', 'forgetful@rateguru.test');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('opens the empty reset-link form from the email step while its field has no address, even after a link went from there', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'forgetful@rateguru.test']);
    $forgot = SIGN_IN_PANEL.' [data-testid="modal-email-first-forgot-password"]';
    $back = FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]';

    $page = visit(route('feed', ['sort' => 'top']))->click('[data-testid="header-login-link"]');
    $page->script('window.__rgSameDocument = "yes"');

    // No address: the dialog's own form that asks for one, in place, and nothing is asked for yet.
    $page->click($forgot)
        ->assertVisible('[data-testid="auth-modal-forgot-password-form"]')
        ->assertVisible('[data-testid="auth-modal-title-forgot-password"]')
        ->assertMissing('[data-testid="modal-email-step"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', '')
        ->assertPathIs('/')
        ->assertQueryStringHas('sort', 'top')
        ->assertScript('window.__rgSameDocument', 'yes');

    waitForScript($page, 'document.activeElement.id', 'modal-forgot-password-email');
    Notification::assertNothingSent();

    // An address typed on the email step: the link goes to it at once.
    $page->click($back)->type('[data-testid="modal-email-first-email"]', 'forgetful@rateguru.test');

    pressAndStayOnThePage($page, $forgot, RESET_LINK_SENT)
        ->assertSeeIn('[data-testid="auth-modal-reset-link-email"]', 'forgetful@rateguru.test');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);

    // The field emptied since: the form, empty, for another address — not where that link went.
    $page->click($back)
        ->type('[data-testid="modal-email-first-email"]', '')
        ->click($forgot)
        ->assertVisible('[data-testid="auth-modal-forgot-password-form"]')
        ->assertMissing('[data-testid="auth-modal-reset-link-sent"]')
        ->assertValue('[data-testid="auth-modal-forgot-password-email"]', '');

    waitForScript($page, 'document.activeElement.id', 'modal-forgot-password-email');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('emails the link from the email step to an address the browser filled in without telling the page', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');

    // As a browser's autofill may: the value is there, and no input event said so.
    $page->script('document.querySelector(\'[data-testid="modal-email-first-email"]\').value = "forgetful@rateguru.test"');

    pressAndStayOnThePage($page, SIGN_IN_PANEL.' [data-testid="modal-email-first-forgot-password"]', RESET_LINK_SENT)
        ->assertSeeIn('[data-testid="auth-modal-reset-link-email"]', 'forgetful@rateguru.test')
        ->assertMissing('[data-testid="auth-modal-forgot-password-form"]');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('leads from the email step of the login page to the page that asks for the address while its field has none, and emails the link to one there', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'forgetful@rateguru.test']);

    // Alpine has drawn the step: the button that waits for it is no longer cloaked.
    $drawn = "! document.querySelector('[data-testid=\"page-email-first-forgot-password\"]').hasAttribute('x-cloak')";

    $page = visit(route('login'));
    waitForScript($page, $drawn);

    $page->click('[data-testid="page-email-first-forgot-password"]');
    waitForScript($page, 'window.location.pathname', '/forgot-password');
    $page->assertVisible('[data-testid="forgot-password-form"]');
    Notification::assertNothingSent();

    // An address there: the link goes to it at once, as it did.
    $page = visit(route('login'));
    waitForScript($page, $drawn);
    $page->type('[data-testid="page-email-first-email"]', 'forgetful@rateguru.test');

    submitAndWaitForNewPage($page, '[data-testid="page-email-first-forgot-password"]')
        ->assertVisible('[data-testid="reset-link-sent"]');
    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

it('gives the focus on the page of its own to the words that the reset link was sent', function () {
    Notification::fake();
    User::factory()->create(['email' => 'forgetful@rateguru.test']);

    $page = visit(route('password.request'))->type('[data-testid="forgot-password-email"]', 'forgetful@rateguru.test');

    submitAndWaitForNewPage($page, '[data-testid="forgot-password-submit"]')
        ->assertVisible('[data-testid="reset-link-sent"]');

    waitForScript($page, 'document.activeElement.textContent.trim()', __('passwords.sent'));
});

it('starts from the email again when opened anew after a wrong password, the refusal gone', function () {
    User::factory()->create(['email' => 'known@rateguru.test']);

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');

    continueWithEmail($page, 'known@rateguru.test', 'password')
        ->type('[data-testid="auth-modal-login-password"]', 'not-the-password');

    // Refused: back on the password, with the reason.
    submitAndWaitForNewPage($page, '[data-testid="auth-modal-login-submit"]')
        ->assertVisible('[data-testid="auth-modal-login-form"]')
        ->assertSeeIn(SIGN_IN_PANEL, 'Wrong email or password.')
        ->click(AUTH_MODAL.' [data-testid="modal-close"]');

    waitForScript($page, AUTH_MODAL_SHOWN, false);

    // Sign up now: the start of the screen, not the password it was left on, and no refusal of the last try.
    $page->click('[data-testid="header-register-link"]')
        ->assertVisible('[data-testid="modal-email-step"]')
        ->assertVisible('[data-testid="auth-modal-title-register"]')
        ->assertMissing('[data-testid="auth-modal-login-form"]')
        ->assertDontSeeIn(SIGN_IN_PANEL, 'Wrong email or password.')
        ->assertValue('[data-testid="modal-email-first-email"]', 'known@rateguru.test');

    continueWithEmail($page, 'someone.else@rateguru.test', 'register')
        ->assertVisible('[data-testid="auth-modal-register-form"]');
});

it('takes a refused reset link\'s words away once the person has moved on from them', function (string $movingOn, string $answered) {
    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');

    // The state itself: the way there from the sign-in screen has its own tests.
    $page->script("() => { window.dispatchEvent(new CustomEvent('open-auth-modal', { detail: { mode: 'forgot-password' } })); return true; }");
    $page->type('[data-testid="auth-modal-forgot-password-email"]', 'nobody@rateguru.test');

    // Refused with a whole page, as without a script, or in place: the words go the same way.
    if ($answered === 'with a new page') {
        $page->script('() => { window.fetch = () => Promise.reject(new TypeError("Failed to fetch")); return true; }');
        submitAndWaitForNewPage($page, '[data-testid="auth-modal-forgot-password-submit"]');
    } else {
        pressAndStayOnThePage($page, '[data-testid="auth-modal-forgot-password-submit"]', "document.querySelectorAll('".FORGOT_PASSWORD_PANEL." [data-server-error]').length === 1");
    }

    $page->assertSeeIn(FORGOT_PASSWORD_PANEL, "We can't find an account with that email address.");

    if ($movingOn === 'types another address') {
        $page->type('[data-testid="auth-modal-forgot-password-email"]', 'someone@rateguru.test');
    } elseif ($movingOn === 'goes to the sign-in screen') {
        $page->click(FORGOT_PASSWORD_PANEL.' [data-testid="auth-switch-to-login"]')->assertVisible(SIGN_IN_PANEL);
    } else {
        $page->click(AUTH_MODAL.' [data-testid="modal-close"]');
        waitForScript($page, AUTH_MODAL_SHOWN, false);
        $page->script("() => { window.dispatchEvent(new CustomEvent('open-auth-modal', { detail: { mode: 'forgot-password' } })); return true; }");
        $page->assertVisible('[data-testid="auth-modal-forgot-password-form"]');
    }

    waitForScript($page, "document.querySelectorAll('".FORGOT_PASSWORD_PANEL." [data-server-error]').length", 0);
})->with(['types another address', 'goes to the sign-in screen', 'closes the dialog and opens it anew'])
    ->with(['in place', 'with a new page']);

it('stays on the email when opened anew, whatever a lookup asked before that still answers', function () {
    User::factory()->create(['email' => 'known@rateguru.test']);

    $page = visit(route('feed'))->click('[data-testid="header-login-link"]');

    // The server answers two seconds late, and says when its answer is in.
    $page->script('(() => { const send = window.fetch.bind(window); window.__rgAnswered = false; window.fetch = (...request) => new Promise((resolve, reject) => window.setTimeout(() => send(...request).then(resolve, reject), 2000)).finally(() => { window.__rgAnswered = true; }); })()');

    $page->type('[data-testid="modal-email-first-email"]', 'known@rateguru.test')
        ->click('[data-testid="modal-email-first-continue"]')
        ->click(AUTH_MODAL.' [data-testid="modal-close"]');

    waitForScript($page, AUTH_MODAL_SHOWN, false);

    $page->click('[data-testid="header-register-link"]');

    // Opened anew before the answer came, so the answer below is one asked before.
    expect($page->script('window.__rgAnswered'))->toBeFalse();

    waitForScript($page, 'window.__rgAnswered');
    $page->script('window.__rgSettled = false; window.setTimeout(() => { window.__rgSettled = true; }, 300)');
    waitForScript($page, 'window.__rgSettled');

    // The answer for the email asked before came, and moved nothing on.
    $page->assertVisible('[data-testid="modal-email-step"]')
        ->assertMissing('[data-testid="auth-modal-login-form"]')
        ->assertVisible('[data-testid="auth-modal-title-register"]');

    continueWithEmail($page, 'someone.new@rateguru.test', 'register');
});

it('puts the focus in the first field of each step', function () {
    User::factory()->create(['email' => 'known@rateguru.test']);

    $page = visit(route('feed'))
        ->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL);

    waitForScript($page, 'document.activeElement.id', 'modal-email-first');

    continueWithEmail($page, 'brand.new@rateguru.test', 'register');
    waitForScript($page, 'document.activeElement.id', 'modal-register-name');

    $page->click('[data-testid="modal-email-first-change"]');
    waitForScript($page, 'document.activeElement.id', 'modal-email-first');

    continueWithEmail($page, 'known@rateguru.test', 'password');
    waitForScript($page, 'document.activeElement.id', 'modal-login-password');
});

it('never takes the focus back from a field the person is already in', function () {
    $page = visit(route('feed'));

    // The person reaches the second field before the dialog's own initial
    // focus has run: exactly what a fast click or a password manager does.
    $focused = $page->script(<<<'JS'
        new Promise((resolve) => {
            window.dispatchEvent(new CustomEvent('open-auth-modal', { detail: { mode: 'register' } }));

            window.Alpine.nextTick(() => {
                document.querySelector('[data-testid="auth-modal-sign-in-panel"] [data-testid="social-google"]').focus();
                resolve(document.activeElement.dataset.testid);
            });
        })
    JS);

    expect($focused)->toBe('social-google');

    // Longer than the whole initial-focus window: the focus must stay put.
    proveNothingHappensFor($page, 1.5, 'the dialog taking the focus back from the field')
        ->assertScript('document.activeElement.dataset.testid', 'social-google');
});

it('leaves the focus in a field the person is typing in elsewhere on the page when a step asks for it', function () {
    // The sign-in page itself: the dialog keeps the focus inside it (trap-focus), so only a page has a field
    // elsewhere for the person to be typing in.
    $page = visit(route('login'));
    waitForScript($page, "!! document.querySelector('[data-testid=\"page-email-first\"]') && !! window.Alpine");

    // A search box, say, that the person moved to while the next step was on its way; then the step asks for the
    // focus, as it does again and again for about a second while it is drawn.
    $focused = $page->script(<<<'JS'
        (() => {
            const box = Object.assign(document.createElement('input'), { type: 'search', id: 'elsewhere' });
            document.body.append(box);
            box.focus();
            window.Alpine.$data(document.querySelector('[data-testid="page-email-first"]')).focus();

            return document.activeElement.id;
        })()
    JS);

    expect($focused)->toBe('elsewhere');
});

it('keeps what is typed in the field it was typed into, however fast', function () {
    $page = visit(route('feed'))->click('[data-testid="header-register-link"]');

    // No pause at all between opening and typing. Then longer than the whole
    // initial-focus window — about a second of retries — for nothing in it to
    // move what was typed: an absence, so a fixed wait.
    $page->type('[data-testid="modal-email-first-email"]', 'fast@rateguru.test');

    proveNothingHappensFor($page, 1.5, 'the dialog moving what was typed')
        ->assertValue('[data-testid="modal-email-first-email"]', 'fast@rateguru.test')
        ->assertScript('document.querySelector(\'[data-testid="modal-email-first"]\').dataset.emailFirstStep', 'email');
});

it('closes with the close button, with Escape and with the backdrop', function () {
    $page = visit(route('feed'));

    $page->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL)
        ->click(AUTH_MODAL.' [data-testid="modal-close"]');

    waitForScript($page, AUTH_MODAL_SHOWN, false);

    $page->click('[data-testid="header-login-link"]')->assertVisible(AUTH_MODAL);

    waitForScript($page, 'document.activeElement.id', 'modal-email-first');

    $page->keys('#modal-email-first', 'Escape');

    waitForScript($page, AUTH_MODAL_SHOWN, false);

    $page->click('[data-testid="header-register-link"]')
        ->assertVisible(AUTH_MODAL)
        // The element a pointer actually meets at the edge of the screen.
        ->assertScript('document.elementFromPoint(4, 300).dataset.testid', 'modal-backdrop');

    $page->script('document.elementFromPoint(4, 300).click()');

    waitForScript($page, AUTH_MODAL_SHOWN, false);
});

it('closes with a press on the dimmed page beside the panel, not with one inside it', function () {
    $page = visit(route('feed'))
        ->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL);

    // The box that centres the panel covers the backdrop everywhere but the
    // dialog's own padding, so it is what a pointer beside the panel meets.
    $beside = AUTH_MODAL.' div:has(> [data-modal-panel])';

    $page->page()->locator(AUTH_MODAL.' [data-modal-panel] h2')->click();

    $page->assertScript(AUTH_MODAL_SHOWN, true);

    $page->page()->locator($beside)->click(['position' => ['x' => 24, 'y' => 200]]);

    waitForScript($page, AUTH_MODAL_SHOWN, false);
});

it('takes Escape for itself, leaving the post open under it', function () {
    ProjectSettings::factory()->create([
        'feature_flags' => ['post_detail_overlay_mode' => true],
    ]);
    Post::factory()->published()->create(['title' => 'A post under the dialog']);

    $page = visit(route('feed'))
        ->resize(1440, 900)
        ->click('[data-testid="post-card"]')
        ->waitForText('A post under the dialog');

    waitForPostDetailOverlayOpen($page);

    $page->click('[data-testid="header-login-link"]')->assertVisible(AUTH_MODAL);

    waitForScript($page, 'document.activeElement.id', 'modal-email-first');

    $page->keys('#modal-email-first', 'Escape');

    waitForScript($page, AUTH_MODAL_SHOWN, false);

    $panelOpen = 'document.querySelector(\'[data-testid="post-detail-overlay"]\').classList.contains(\'translate-x-0\')';

    $page->assertScript($panelOpen, true);

    // With the dialog closed, Escape is the post's again.
    $page->keys('[data-testid="post-detail-overlay"]', 'Escape');

    waitForScript($page, $panelOpen, false);
});

it('locks the page scroll while it is open and gives it back afterwards', function () {
    Post::factory()->published()->count(12)->create();

    $page = visit(route('feed'))
        ->assertScript('document.documentElement.style.overflow', '')
        ->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL);

    waitForScript($page, 'document.documentElement.style.overflow', 'hidden');

    $page->click(AUTH_MODAL.' [data-testid="modal-close"]');

    waitForScript($page, 'document.documentElement.style.overflow', '');
});

it('shows Remember me only as checked or not: the white check on the accent, and no focus ring', function () {
    User::factory()->create(['email' => 'remembered@rateguru.test']);

    $page = visit(route('feed'))
        ->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL);

    continueWithEmail($page, 'remembered@rateguru.test', 'password')
        ->click('#modal-login-remember');

    waitForScript($page, 'document.activeElement.id', 'modal-login-remember');

    $box = "getComputedStyle(document.querySelector('#modal-login-remember'))";

    // Filled with the accent it is coloured in, not left on the dark card
    // under a white check; every focus shadow is zero-sized, and no outline.
    waitForScript($page, "document.querySelector('#modal-login-remember').checked");
    waitForScript($page, "{$box}.backgroundColor === {$box}.color");
    waitForScript($page, "{$box}.backgroundImage.includes('data:image/svg+xml')");
    waitForScript($page, "{$box}.boxShadow === 'none' || {$box}.boxShadow.split(/,(?![^(]*\\))/).every(shadow => shadow.includes('0px 0px 0px 0px'))");
    waitForScript($page, "{$box}.outlineStyle", 'none');

    // Unchecked again, and still focused: no ring there either.
    $page->click('#modal-login-remember');
    waitForScript($page, "document.querySelector('#modal-login-remember').checked", false);
    waitForScript($page, 'document.activeElement.id', 'modal-login-remember');
    waitForScript($page, "{$box}.boxShadow === 'none' || {$box}.boxShadow.split(/,(?![^(]*\\))/).every(shadow => shadow.includes('0px 0px 0px 0px'))");
    waitForScript($page, "{$box}.outlineStyle", 'none');
});

it('sits above the header and the page', function () {
    $page = visit(route('feed'))
        ->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL);

    // Where the header's brand link is, the dialog's backdrop is on top.
    waitForScript($page, 'document.elementFromPoint(4, 30).dataset.testid', 'modal-backdrop');
    waitForScript($page, 'document.elementFromPoint(window.innerWidth / 2, window.innerHeight / 2).closest(\'[data-testid="auth-modal"]\') !== null');
});

it('opens as Create account when a guest presses upload, the email first, without the old toast', function () {
    visit(route('feed'))
        ->click('[data-testid="guest-upload-button"]')
        ->assertVisible(AUTH_MODAL)
        ->assertVisible('[data-testid="auth-modal-title-register"]')
        ->assertVisible('[data-testid="modal-email-step"]')
        ->assertMissing('[data-testid="auth-modal-register-form"]')
        ->assertScript('document.querySelectorAll(\'[data-testid="toast-container"] > div\').length', 0)
        ->assertDontSee('Create an account or sign in to upload a post.')
        ->assertPathIs('/');
});

it('opens in login mode over the same page when a guest votes on a post or answers its rating', function () {
    $this->seed(DefaultRatingConfigurationSeeder::class);
    $post = Post::factory()->published()->create(['title' => 'Guest Vote Post']);
    $option = RatingGroup::query()->where('key', 'type')->firstOrFail()->options()->active()->firstOrFail();

    $page = visit(route('feed', ['sort' => 'top']))
        ->assertSee('Guest Vote Post')
        ->assertMissing(AUTH_MODAL);

    // A value on window survives only as long as the document does.
    $page->script('window.__rgSameDocument = "yes"');

    // The server refuses the vote, and its answer opens the dialog: there is
    // a round trip to wait for.
    $page->click("[data-testid=\"post-upvote-button-{$post->id}\"]");
    waitForScript($page, AUTH_MODAL_SHOWN);

    $page->assertVisible('[data-testid="modal-email-step"]')
        ->assertMissing('[data-testid="auth-modal-register-form"]')
        // The reason stays on the card, for when the dialog is closed.
        ->assertSeeIn('[data-testid="post-card-vote-error"]', 'Log in to vote.')
        ->assertPathIs('/')
        ->assertQueryStringHas('sort', 'top')
        ->assertScript('window.__rgSameDocument', 'yes')
        ->assertScript('document.querySelector(\''.SIGN_IN_PANEL.' [data-auth-return-input]\').value', '/?sort=top');

    waitForScript($page, 'document.activeElement.id', 'modal-email-first');
    $page->keys('#modal-email-first', 'Escape');
    waitForScript($page, AUTH_MODAL_SHOWN, false);

    $page->click("[data-testid=\"rating-option-{$post->id}-{$option->id}\"]");
    waitForScript($page, AUTH_MODAL_SHOWN);

    $page->assertVisible('[data-testid="modal-email-step"]')
        ->assertScript('window.__rgSameDocument', 'yes');

    expect(PostVote::query()->count())->toBe(0)
        ->and(RatingVote::query()->count())->toBe(0);
});

it('opens in login mode over the post\'s page when a guest votes on one of its comments', function () {
    $post = Post::factory()->published()->create();
    Comment::factory()->create(['post_id' => $post->id, 'body' => 'Lovely plating']);

    $page = visit(route('posts.show', $post))
        ->assertSee('Lovely plating')
        ->assertMissing(AUTH_MODAL);

    // A value on window survives only as long as the document does.
    $page->script('window.__rgSameDocument = "yes"');

    // From the rendered comment thread to the dialog: the refusal travels as
    // the comment's own answer, and the dialog opens over the same page.
    $page->click('[data-testid="comment-voting"]:visible button[aria-label="'.__('ui.a11y.vote_up').'"]');

    waitForScript($page, AUTH_MODAL_SHOWN);
    $page->assertVisible(SIGN_IN_PANEL)
        ->assertSeeIn('@comment-voting-error', __('ui.voting.errors.guest_comment'))
        ->assertPathIs(route('posts.show', $post, absolute: false))
        ->assertScript('window.__rgSameDocument', 'yes');

    // Signing in comes back to this post.
    expect($page->script('document.querySelector(\''.SIGN_IN_PANEL.' [data-auth-return-input]\').value'))
        ->toBe(route('posts.show', $post, absolute: false));

    expect(CommentVote::query()->count())->toBe(0);
});

it('returns to the post the person was reading after signing in', function () {
    $post = Post::factory()->published()->create(['title' => 'Return Here Post']);
    User::factory()->create(['email' => 'modal-post@rateguru.test']);

    $page = visit(route('posts.show', $post))
        ->click('[data-testid="header-login-link"]');

    continueWithEmail($page, 'modal-post@rateguru.test', 'password')
        ->type('[data-testid="auth-modal-login-password"]', 'password');

    submitAndWaitForNewPage($page, '[data-testid="auth-modal-login-submit"]')
        ->assertPresent('[data-testid="header-auth-actions"]')
        ->assertPathIs(route('posts.show', $post, absolute: false))
        ->assertSee('Return Here Post');

    assertAuthenticated();
});

it('reopens on the rest of a new account on the same page after a validation error', function () {
    $page = visit(route('feed', ['sort' => 'top']))
        ->click('[data-testid="header-register-link"]');

    continueWithEmail($page, 'modal.person@rateguru.test', 'register')
        ->type('[data-testid="auth-modal-register-name"]', 'Modal Person')
        ->type('[data-testid="auth-modal-register-password"]', 'short')
        ->type('[data-testid="auth-modal-register-password-confirmation"]', 'short')
        ->check('[data-testid="auth-modal-register-age-terms-box"]');

    submitAndWaitForNewPage($page, '[data-testid="auth-modal-register-submit"]')
        ->assertPathIs('/')
        ->assertQueryStringHas('sort', 'top')
        ->assertVisible(AUTH_MODAL)
        ->assertVisible('[data-testid="auth-modal-register-form"]')
        ->assertMissing('[data-testid="auth-modal-login-form"]')
        ->assertSeeIn(SIGN_IN_PANEL, 'The password field must be at least 8 characters.')
        ->assertSeeIn('[data-testid="modal-email-first-shown"]', 'modal.person@rateguru.test')
        ->assertValue('[data-testid="auth-modal-register-name"]', 'Modal Person')
        ->assertValue('[data-testid="auth-modal-register-password"]', '');

    assertGuest();
});

it('registers from the modal and stays on the page', function () {
    // The browser test server runs inside this process, so the guard hands the
    // very instance RegisterUserAction created to the next request — without
    // the column defaults (status) a real request reads back from the database.
    Event::listen(Registered::class, fn (Registered $event) => $event->user->refresh());

    $page = visit(route('feed', ['sort' => 'hot']))
        ->click('[data-testid="header-register-link"]');

    continueWithEmail($page, 'newcomer@rateguru.test', 'register')
        ->type('[data-testid="auth-modal-register-name"]', 'Modal Newcomer')
        ->type('[data-testid="auth-modal-register-password"]', 'password')
        ->type('[data-testid="auth-modal-register-password-confirmation"]', 'password')
        ->check('[data-testid="auth-modal-register-age-terms-box"]');

    submitAndWaitForNewPage($page, '[data-testid="auth-modal-register-submit"]')
        ->assertPresent('[data-testid="header-auth-actions"]')
        ->assertPathIs('/')
        ->assertQueryStringHas('sort', 'hot');

    assertAuthenticated();
    expect(User::query()->where('email', 'newcomer@rateguru.test')->exists())->toBeTrue();
});

it('points the provider links and the form at the page the person is on now, not the one the server drew', function () {
    $page = visit(route('feed', ['sort' => 'top']));

    // The server drew every return path as /?sort=top. Livewire moves the
    // address without a reload, as it does when the feed is re-sorted: only
    // the modal itself can know the page is somewhere else by now.
    $page->script("() => { history.pushState(null, '', '/?sort=newest'); return true; }");

    $page->click('[data-testid="header-login-link"]')
        ->assertVisible(AUTH_MODAL);

    $href = $page->script('document.querySelector(\''.SIGN_IN_PANEL.' [data-testid="social-google"]\').href');
    parse_str((string) parse_url((string) $href, PHP_URL_QUERY), $query);

    expect(parse_url((string) $href, PHP_URL_PATH))->toBe('/auth/google')
        ->and($query)->toBe(authModalFields('login', '/?sort=newest'))
        ->and($page->script('document.querySelector(\''.SIGN_IN_PANEL.' [data-auth-return-input]\').value'))->toBe('/?sort=newest');
});

it('fits a phone screen on every step, with every control reachable', function (string $opens, ?string $email, string $last, array $viewport) {
    $page = visit(route('feed'))->resize(...$viewport);

    // The upload button is one of the controls the header puts away where the row has no room for it, and a
    // click on a control that is not drawn never returns: it is waited for first, so one put away fails here.
    waitForScript($page, "document.querySelector('{$opens}').checkVisibility()");
    $page->click($opens);

    $page->assertVisible(AUTH_MODAL)
        ->assertVisible(AUTH_MODAL.' [data-testid="modal-close"]');

    // The registration form is the step a new email goes on to.
    if ($email !== null) {
        continueWithEmail($page, $email, 'register');
    }

    $panel = SIGN_IN_PANEL;

    // Settled: the panel's first field has the focus, so nothing will scroll any more, and on a phone the sheet
    // has come all the way up from the bottom.
    waitForScript($page, 'document.activeElement.matches(\''.$panel.' [data-auth-initial-focus]\')');
    waitForScript($page, 'document.querySelector(\''.AUTH_MODAL.' [data-modal-panel]\').getAnimations().length === 0');

    expect($page->script('document.documentElement.scrollWidth - window.innerWidth'))->toBeLessThanOrEqual(1);

    $dialog = $page->script('(() => { const r = document.querySelector(\''.AUTH_MODAL.' [data-testid="modal-body"]\').parentElement.getBoundingClientRect(); return [r.left, r.right, r.top, r.bottom, window.innerWidth, window.innerHeight]; })()');

    expect($dialog[0])->toBeGreaterThanOrEqual(0)
        ->and($dialog[1])->toBeLessThanOrEqual($dialog[4])
        ->and($dialog[2])->toBeGreaterThanOrEqual(0)
        ->and($dialog[3])->toBeLessThanOrEqual($dialog[5])
        ->and($dialog[1] - $dialog[0])->toBeGreaterThanOrEqual($dialog[4] - 48);

    $reach = $page->script('(() => {
        const body = document.querySelector(\''.AUTH_MODAL.' [data-testid="modal-body"]\');
        const close = document.querySelector(\''.AUTH_MODAL.' [data-testid="modal-close"]\');
        const before = close.getBoundingClientRect().top;
        const inView = (el) => { const r = el.getBoundingClientRect(); return r.top >= 0 && r.bottom <= window.innerHeight && r.left >= 0 && r.right <= window.innerWidth; };
        const reachable = [...document.querySelectorAll(\''.$panel.' input:not([type=hidden]), '.$panel.' button, '.$panel.' a\')].filter((el) => el.getClientRects().length > 0).every((el) => {
            el.scrollIntoView({ block: "center" });
            return inView(el);
        });
        body.scrollTop = body.scrollHeight;
        const last = inView(document.querySelector(\''.$panel.' [data-testid="'.$last.'"]\'));
        const c = close.getBoundingClientRect();
        return [reachable, last, c.top === before, c.top >= 0 && c.bottom <= window.innerHeight];
    })()');

    expect($reach)->toBe([true, true, true, true]);

    $page->click(AUTH_MODAL.' [data-testid="modal-close"]');

    waitForScript($page, AUTH_MODAL_SHOWN, false);
})->with([
    'the email' => ['[data-testid="header-login-link"]', null, 'modal-email-first-continue'],
    // A narrow phone's header may have room for Log in alone: a new email goes on to the registration form.
    'register' => ['[data-testid="header-login-link"]', 'phone.newcomer@rateguru.test', 'auth-modal-register-submit'],
    'register from upload' => ['[data-testid="guest-upload-button"]', 'upload.newcomer@rateguru.test', 'auth-modal-register-submit'],
])->with([
    'small phone' => [MobileViewports::SMALL_MOBILE],
    'phone with the keyboard open' => [[375, 480]],
]);

it('leaves the upload modal of a signed-in user as it was', function () {
    Pest\Laravel\actingAs(User::factory()->create());

    $page = visit(route('feed'))->assertNotPresent('[data-testid="auth-modal-root"]');

    openUploadForm($page)
        ->assertVisible('[data-testid="upload-modal"]')
        ->assertSee('Create post')
        // The shared modal's new behaviours are opt-in: this one took none.
        ->assertScript('document.documentElement.style.overflow', '')
        ->assertNotPresent('[data-testid="upload-modal"] [data-testid="modal-body"]');
});
