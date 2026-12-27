<?php

use App\Actions\Games\ChangeGameFlowAction;
use App\Enums\GameAccountOutcome;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Models\GameAttempt;
use App\Models\GameEmailCapture;
use App\Models\GameEvent;
use App\Models\ProjectSettings;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Games\Flow\GameFlowTemplate;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/*
 * A live game in a real browser: a guest plays it through at every width,
 * the page never wider than the screen; a refresh in the middle carries on
 * from the next pair; the email step keeps the address; a guest signs up on
 * the result in two steps and comes back to it signed in, the result theirs;
 * and logging in instead opens the site's own dialog.
 *
 * Each round waits for its Next button (buttonPacedGame()), so no timer races
 * a click.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(2);
});

it('lets a guest play to the result at every width, never wider than the screen', function (int $width) {
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, $width);

    $page->assertVisible('[data-testid="game-step-landing"]');
    $page->click('[data-testid="game-start"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round", '0', 10.0);

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();

    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-profile\"]')");

    expect($page->script("document.querySelector('[data-testid=\"game-score\"]').textContent.trim()"))->toContain('2 of 2')
        ->and($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse()
        ->and(GameAttempt::query()->sole()->isCompleted())->toBeTrue();

    $page->assertNoJavaScriptErrors();
})->with([1440, 1280, 1024, 390, 360]);

it('says Next is on its way while the next pair loads, and takes no second press', function () {
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round", '0', 10.0);
    pickInGame($page, 0);

    // The next pair held on its way until released, and each time the page asks for it counted.
    $page->script(<<<'JS'
        (() => {
            const send = window.fetch;
            window.__rgNextAsked = 0;
            window.fetch = (input, init = {}) => {
                if (! String(init.body ?? '').includes('"method":"next"')) {
                    return send(input, init);
                }

                window.__rgNextAsked++;

                return new Promise((resolve) => (window.__rgReleaseNext = resolve)).then(() => send(input, init));
            };
        })()
    JS);
    $page->script('document.querySelector(\'[data-testid="game-next"]\').click()');
    waitForScript($page, "document.querySelector('[data-testid=\"game-next\"]')?.getAttribute('aria-busy') === 'true' && window.__rgNextAsked === 1");

    // Pressed again while the next pair is held on its way: the button takes it as nothing.
    $page->script('document.querySelector(\'[data-testid="game-next"]\').click()');
    $page->script('window.__rgReleaseNext()');
    waitForScript($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'", true, 10.0);
    proveNothingHappensFor($page, 1, 'the second press asking for the pair after');

    expect($page->script('window.__rgNextAsked'))->toBe(1);
});

it('carries on from the next pair after a refresh in the middle of a game', function () {
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 1);

    $page = visitGame($this->draft['game']->slug, 390);
    waitForScript($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round", '1', 10.0);

    expect(GameAttempt::query()->count())->toBe(1)
        ->and(GameAttempt::query()->sole()->rounds_answered)->toBe(1);

    $page->assertNoJavaScriptErrors();
});

it('keeps the email a guest leaves before the result, sending nothing', function () {
    $flow = app(ChangeGameFlowAction::class)->create($this->draft['admin'], $this->draft['game'], 'Email first', GameFlowTemplate::EmailBeforeResult);
    $this->draft['flow'] = $flow;
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    // The result preview, then the email step.
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-step-result_preview\"]')");
    $page->click('[data-testid="game-step-result_preview"] [data-testid="game-continue"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-email\"]')", true, 10.0);

    $page->type('[data-testid="game-email"]', 'guest@example.test');
    $page->click('[data-testid="game-email-submit"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-profile\"]')", true, 10.0);

    expect(GameEmailCapture::query()->sole()->email)->toBe('guest@example.test')
        ->and(GameEmailCapture::query()->sole()->marketing_consent)->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('signs a guest up on the result in two steps, back on it signed in, the result theirs and their name on the card', function () {
    // The browser test server runs inside this process, so the guard hands the
    // very instance RegisterUserAction created to the next request — without
    // the column defaults (status) a real request reads back from the database.
    Event::listen(Registered::class, fn (Registered $event) => $event->user->refresh());
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 1);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-signup-email\"]')");

    $page->type('[data-testid="game-signup-email"]', 'new.player@example.test');
    $page->click('[data-testid="game-signup-continue"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-signup\"]').dataset.signupStep === 'details'", true, 10.0);
    $page->assertSee('new.player@example.test');

    $page->type('[data-testid="game-signup-name"]', 'New Player');
    $page->type('[data-testid="game-signup-password"]', 'a-long-enough-password');
    $page->check('[data-testid="game-signup-age-terms-box"]');
    $page->click('[data-testid="game-signup-submit"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-step-full_result\"]') && ! document.querySelector('[data-testid=\"game-signup\"]')", true, 15.0);

    $user = User::query()->where('email', 'new.player@example.test')->sole();
    $attempt = GameAttempt::query()->sole();

    expect($user->name)->toBe('New Player')
        ->and($attempt->user_id)->toBe($user->id)
        ->and($attempt->account_outcome)->toBe(GameAccountOutcome::Registered)
        ->and(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->pluck('provider')->all())->toBe(['email']);

    // Their name on the card now, where the site's address was.
    $page->assertSee('Your name is on the card now: @'.$user->username)
        ->assertSeeIn('[data-testid="game-byline"]', '@'.$user->username);
    $page->assertNoJavaScriptErrors();
});

it('signs a guest up before the result, the email opening in place under Continue with email, and shows them the result as theirs', function () {
    Event::listen(Registered::class, fn (Registered $event) => $event->user->refresh());
    replaceFlowSteps($this->draft['flow'], [GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::ResultPreview, GameFlowStepType::FullResult], settings: [
        'result_preview' => ['ask_signup' => true, 'not_now' => false],
    ]);
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-step-result_preview\"] [data-testid=\"game-signup-email-open\"]')");

    // The email field waits behind its button, and opens in place.
    expect($page->script("getComputedStyle(document.querySelector('[data-testid=\"game-signup-email\"]')).display === 'none' || ! document.querySelector('[data-testid=\"game-signup-email\"]').offsetParent"))->toBeTrue();
    $page->click('[data-testid="game-signup-email-open"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-signup-email\"]').offsetParent", true, 10.0);

    $page->type('[data-testid="game-signup-email"]', 'before.result@example.test');
    $page->click('[data-testid="game-signup-continue"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-signup\"]').dataset.signupStep === 'details'", true, 10.0);
    $page->type('[data-testid="game-signup-name"]', 'Before Result');
    $page->type('[data-testid="game-signup-password"]', 'a-long-enough-password');
    $page->check('[data-testid="game-signup-age-terms-box"]');
    $page->click('[data-testid="game-signup-submit"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-step-full_result\"]') && ! document.querySelector('[data-testid=\"game-signup\"]')", true, 15.0);

    $user = User::query()->where('email', 'before.result@example.test')->sole();

    expect(GameAttempt::query()->sole()->user_id)->toBe($user->id)
        ->and($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();
    $page->assertSeeIn('[data-testid="game-byline"]', '@'.$user->username);
    $page->assertNoJavaScriptErrors();
});

it('logs a returning player in from the result: the email first, then their password, and the result theirs', function () {
    $user = User::factory()->create(['email' => 'returning@example.test', 'username' => 'returning']);
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-signup-email\"]')");

    // An address with an account goes on to its password, posted to the site's login.
    $page->type('[data-testid="game-signup-email"]', 'Returning@Example.test');
    $page->click('[data-testid="game-signup-continue"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-signup\"]').dataset.signupStep === 'password'", true, 10.0);
    waitForScript($page, 'document.activeElement.dataset.testid', 'game-signin-password');
    $page->assertSee('returning@example.test');

    $page->type('[data-testid="game-signin-password"]', 'password');
    $page->click('[data-testid="game-signin-submit"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-step-full_result\"]') && ! document.querySelector('[data-testid=\"game-signup\"]')", true, 15.0);

    // The email sent counts as signing up begun with it, whatever it turned out to need.
    expect(GameAttempt::query()->sole()->user_id)->toBe($user->id)
        ->and(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->pluck('provider')->all())->toBe(['email']);
    $page->assertSeeIn('[data-testid="game-byline"]', '@returning');
    $page->assertNoJavaScriptErrors();
});

it('emails a player the link to choose a password, and says so over the result they are on', function (?string $password, string $step, string $button, string $words) {
    Notification::fake();
    $user = User::factory()->create(['email' => 'returning@example.test', 'password' => $password]);
    SocialAccount::factory()->google()->for($user)->create();
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-signup-email\"]')");

    $page->type('[data-testid="game-signup-email"]', 'returning@example.test');
    $page->click('[data-testid="game-signup-continue"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-signup\"]').dataset.signupStep", $step);

    pressAndStayOnThePage($page, "[data-testid=\"{$button}\"]", "!! document.querySelector('[data-testid=\"auth-modal-reset-link-sent\"]')?.getClientRects().length")
        ->assertPathIs('/games/'.$this->draft['game']->slug)
        ->assertSeeIn('[data-testid="auth-modal-reset-link-sent"]', $words)
        ->assertPresent('[data-testid="game-signup"]');
    Notification::assertSentTo($user, ResetPassword::class);
    $page->assertNoJavaScriptErrors();
})->with([
    'a first one' => [null, 'provider', 'game-signin-set-password', 'We sent a link to set your password to returning@example.test.'],
    'one forgotten' => ['a-long-enough-password', 'password', 'game-signin-forgot', 'returning@example.test'],
]);

it('counts a copied link only once the clipboard took it, and offers the link to copy by hand when it refused', function () {
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-share-copy\"]')");

    $copies = fn (): int => GameEvent::query()->where('type', GameEventType::ShareClicked)->where('provider', 'copy_link')->count();
    $fallbackShown = "getComputedStyle(document.querySelector('[data-testid=\"game-share-copy-fallback\"]')).display !== 'none'";
    $attempt = GameAttempt::query()->sole();

    // Refused, the way an in-app browser refuses it: the link, selected, to copy
    // by hand, and nothing sent to be counted.
    $page->script("(() => { navigator.clipboard.writeText = () => Promise.reject(new DOMException('Denied', 'NotAllowedError')) })()");
    watchLivewireUpdates($page);
    $page->click('[data-testid="game-share-copy"]');
    waitForScript($page, $fallbackShown, true, 10.0);

    expect(livewireUpdatesSinceWatching($page)['fetches'])->toBe(0)
        ->and($page->script("document.querySelector('[data-testid=\"game-share-copy-url\"]').value"))
        ->toBe(route('games.result', ['slug' => $this->draft['game']->slug, 'version' => 1, 'profile' => $attempt->profile_key]))
        ->and($page->script("(() => { const input = document.querySelector('[data-testid=\"game-share-copy-url\"]'); return input.selectionStart === 0 && input.selectionEnd === input.value.length })()"))->toBeTrue();
    $page->assertSee('Could not copy automatically. Select and copy manually.');

    // Taken: counted, once, and the fallback put away.
    $page->script('(() => { navigator.clipboard.writeText = () => Promise.resolve() })()');
    $page->click('[data-testid="game-share-copy"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-share-copy\"]').textContent.trim()", 'Link copied', 10.0);
    eventually(fn () => expect($copies())->toBe(1), 10.0);

    expect($page->script($fallbackShown))->toBeFalse();
    $page->assertNoJavaScriptErrors();
});

it('keeps every share way’s name whole on a phone, in Russian’s long names, the copy button as wide once it says copied', function (int $width) {
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, $width, 'ru');

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-share-copy\"]')");

    // A name wider than its way would be cut: none is, the two-word ones on two lines.
    $cut = "[...document.querySelectorAll('[data-testid=\"game-share\"] .rg-game__share-name')].filter(name => name.offsetParent && name.scrollWidth > name.clientWidth + 1).map(name => name.textContent.trim())";
    $copyName = "document.querySelector('[data-testid=\"game-share-copy\"] .rg-game__share-name').textContent.trim()";
    $copyWidth = "document.querySelector('[data-testid=\"game-share-copy\"]').getBoundingClientRect().width";

    expect($page->script($copyName))->toBe('Скопировать ссылку')
        ->and($page->script($cut))->toBe([])
        ->and($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();

    $before = $page->script($copyWidth);
    $page->script('(() => { navigator.clipboard.writeText = () => Promise.resolve() })()');
    $page->click('[data-testid="game-share-copy"]');
    waitForScript($page, $copyName, 'Ссылка скопирована', 10.0);

    // The copy button keeps the width of the wider of its two names, so the row doesn't shift.
    expect($page->script($copyWidth))->toBe($before)
        ->and($page->script($cut))->toBe([]);
    $page->assertNoJavaScriptErrors();
})->with([390, 360]);

it('opens the site’s log-in dialog from the result instead', function () {
    buttonPacedGame($this->draft);
    liveGame($this->draft);
    $page = visitGame($this->draft['game']->slug, 1280);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-option-0\"]')", true, 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 1);
    nextInGame($page, "!! document.querySelector('[data-testid=\"game-signup-login\"]')");

    $page->click('[data-testid="game-signup-login"]');
    waitForScript($page, 'getComputedStyle(document.querySelector(\'[data-testid="auth-modal"]\')).display !== "none"', true, 10.0);

    $page->assertVisible('[data-testid="auth-modal-sign-in-panel"]');
    $page->assertNoJavaScriptErrors();
});
