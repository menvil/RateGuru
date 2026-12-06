<?php

use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameFlowStep;
use App\Models\ProjectSettings;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/*
 * Google's own sign-in button in a real browser, Google's script stood in for
 * by one that draws a plain button and hands back the token the test signs:
 * the button drawn in place of the site's link, the link hidden only then;
 * a press signs in over the page and the page goes where the server says —
 * on a game's lock, back to the result, Google's card offered there by itself.
 */

/** Google's script, stood in for: a button each renderButton draws, pressing it hands back window.__gis.credential as Google names a button's. */
function googleSignInStub(): string
{
    return 'data:text/javascript,'.rawurlencode(<<<'JS'
        window.__gis = { buttons: 0, prompted: 0, credential: '' };
        window.google = { accounts: { id: {
            initialize(options) { window.__gis.options = options; },
            renderButton(holder, options) {
                window.__gis.buttons++;
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = 'Google stub';
                button.dataset.testid = 'gis-stub';
                // As Google draws its button: the width asked for, in pixels, which no column shrinks.
                button.style.width = options.width + 'px';
                button.style.flex = 'none';
                button.addEventListener('click', () => { options.click_listener?.(); window.__gis.options.callback({ credential: window.__gis.credential, select_by: 'btn' }); });
                holder.appendChild(button);
            },
            prompt() { window.__gis.prompted++; },
        } } };
    JS);
}

beforeEach(function () {
    // The browser's server answers every request in this one process, keeping the signed-in account as it was made — without
    // the status the database gave it, which the next request's guard reads as a closed account. Read back as a request of its
    // own reads it.
    Event::listen(Login::class, fn (Login $login) => $login->user instanceof User && $login->user->refresh());
    Cache::flush();
    fakeGoogleSigningKeys();
    config(['services.google.sign_in_script' => googleSignInStub()]);
    ProjectSettings::factory()->create(['feature_flags' => ['google_one_tap' => true, 'allow_games' => true]]);
});

/** The token for the nonce the page handed Google, given to the stand-in to hand back. */
function giveGoogleToken(mixed $page): void
{
    $nonce = $page->script("JSON.parse(document.querySelector('meta[name=\"rg-google-sign-in\"]').content).nonce");
    $page->script('window.__gis.credential = '.json_encode(googleIdToken($nonce)));
}

it('draws Google’s button in place of the site’s link and signs in over the page', function (int $width) {
    $page = visit('/login')->resize($width, 900);

    waitForScript($page, "!! document.querySelector('[data-testid=\"google-sign-in\"] [data-testid=\"gis-stub\"]')", true, 10.0);

    expect($page->script("document.querySelector('[data-testid=\"social-google\"]').hidden"))->toBeTrue()
        ->and($page->script('window.__gis.options.client_id'))->toBe('testing-google-client-id')
        ->and($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();

    giveGoogleToken($page);
    $page->click('[data-testid="gis-stub"]');
    waitForScript($page, "window.location.pathname !== '/login'", true, 10.0);

    // Signed in: the page no longer hands Google anything, a guest's alone.
    waitForScript($page, "! document.querySelector('meta[name=\"rg-google-sign-in\"]')", true, 10.0);
    expect(User::query()->where('email', 'tapper@gmail.com')->exists())->toBeTrue();

    $page->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('draws Google’s button as wide as the buttons beside it, and again when the window changes width', function () {
    $page = visit('/register')->resize(1280, 900);
    $widths = "[document.querySelector('[data-testid=\"google-sign-in\"] [data-testid=\"gis-stub\"]')?.offsetWidth, document.querySelector('[data-testid=\"social-facebook\"]').offsetWidth]";

    waitForScript($page, "!! document.querySelector('[data-testid=\"google-sign-in\"] [data-testid=\"gis-stub\"]')", true, 10.0);
    [$google, $facebook] = $page->script($widths);

    expect($google)->toBe(min(400, $facebook));

    // A phone's width, or one turned: the button is drawn again to the new width, never past the screen's edge.
    $drawn = $page->script('window.__gis.buttons');
    $page->resize(360, 800);
    waitForScript($page, "window.__gis.buttons > {$drawn} && (() => { const [g, f] = {$widths}; return g === Math.min(400, f); })()", true, 10.0);

    expect($page->script('document.documentElement.scrollWidth > window.innerWidth'))->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('brings the site’s link back when Google’s button, drawn again for a new width, does not come', function () {
    // Google's first button draws; asked again, it gives nothing.
    config(['services.google.sign_in_script' => 'data:text/javascript,'.rawurlencode('window.__rendered = 0; window.google = { accounts: { id: { initialize() {}, renderButton(holder, options) { window.__rendered++; if (window.__rendered === 1) { const b = document.createElement("button"); b.style.width = options.width + "px"; b.style.flex = "none"; b.dataset.testid = "gis-stub"; holder.appendChild(b); } }, prompt() {} } } };')]);
    $page = visit('/register')->resize(1280, 900);

    waitForScript($page, "!! document.querySelector('[data-testid=\"gis-stub\"]') && document.querySelector('[data-testid=\"social-google\"]').hidden", true, 10.0);

    $page->resize(360, 800);
    // Five seconds for the button drawn again; then the empty place goes and the link is back.
    waitForScript($page, "window.__rendered >= 2 && ! document.querySelector('[data-testid=\"google-sign-in-button\"]') && ! document.querySelector('[data-testid=\"social-google\"]').hidden", true, 10.0);

    $page->assertNoJavaScriptErrors();
});

it('keeps the site’s link when Google’s button never draws', function () {
    // Google's script loads, and its button draws nothing — as a client this site is not listed for can.
    config(['services.google.sign_in_script' => 'data:text/javascript,'.rawurlencode('window.__rendered = 0; window.google = { accounts: { id: { initialize() {}, renderButton() { window.__rendered++; }, prompt() {} } } };')]);
    $page = visit('/login')->resize(390, 900);

    // Google was asked for its button — again, if the column settled to another width — and gave none: the link is still there.
    waitForScript($page, 'window.__rendered >= 1', true, 10.0);
    expect($page->script("document.querySelector('[data-testid=\"social-google\"]').hidden"))->toBeFalse();

    // Five seconds for the button; then the empty place goes and the link is all there is.
    waitForScript($page, "! document.querySelector('[data-testid=\"google-sign-in-button\"]')", true, 10.0);

    expect($page->script("document.querySelector('[data-testid=\"social-google\"]').hidden"))->toBeFalse();

    $page->assertNoJavaScriptErrors();
});

it('keeps the site’s link when Google’s script cannot load', function () {
    // A script that loads and gives the page nothing, as a blocked one does.
    config(['services.google.sign_in_script' => 'data:text/javascript,'.rawurlencode('void 0;')]);
    $page = visit('/login')->resize(390, 900);

    waitForScript($page, "!! document.querySelector('[data-testid=\"social-google\"]')", true, 10.0);
    // Half a second: the script loads at once from its data address, and a link hidden for it would be hidden by then.
    proveNothingHappensFor($page, 0.5, 'the site’s link hidden for a button that never came');

    expect($page->script("document.querySelector('[data-testid=\"social-google\"]').hidden"))->toBeFalse()
        ->and($page->script("document.querySelector('[data-testid=\"gis-stub\"]')"))->toBeNull();
});

it('offers Google’s card on a game’s lock and its button there, and opens the result once signed in', function () {
    $draft = publishableGameDraft(2);
    buttonPacedGame($draft);
    GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::FullResult->value)->get()
        ->each(fn (GameFlowStep $step) => $step->forceFill(['settings' => [...$step->settings, 'guest_result' => 'hidden', 'offer_result' => false, 'google_card' => true]])->save());
    liveGame($draft);
    $page = visitGame($draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round", '0', 10.0);
    pickInGame($page, 0);
    nextInGame($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round === '1'");
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-result-locked]')");

    waitForScript($page, "window.__gis?.prompted === 1 && !! document.querySelector('[data-testid=\"game-signup-google-sign-in\"] [data-testid=\"gis-stub\"]')", true, 10.0);

    // As wide as the sign-up's own buttons beside it.
    expect($page->script("document.querySelector('[data-testid=\"game-signup-google\"]').hidden"))->toBeTrue()
        ->and($page->script("document.querySelector('[data-testid=\"game-signup-google-sign-in\"] [data-testid=\"gis-stub\"]').offsetWidth"))
        ->toBe($page->script("document.querySelector('[data-testid=\"game-signup-email-open\"]').offsetWidth"));

    giveGoogleToken($page);
    $page->click('[data-testid="game-signup-google-sign-in"] [data-testid="gis-stub"]');
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-score\"]') && ! document.querySelector('[data-result-locked]')", true, 10.0);

    expect(GameAttempt::query()->sole()->user_id)->toBe(User::query()->where('email', 'tapper@gmail.com')->sole()->id)
        // The press counted as the link's click does, before the sign-in went on.
        ->and(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->pluck('provider')->all())->toBe(['google']);

    $page->assertNoJavaScriptErrors();
});

it('signs in through Google’s card on a game’s lock, the tap counted as a press', function () {
    $draft = publishableGameDraft(1);
    buttonPacedGame($draft);
    GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::FullResult->value)->get()
        ->each(fn (GameFlowStep $step) => $step->forceFill(['settings' => [...$step->settings, 'guest_result' => 'hidden', 'offer_result' => false, 'google_card' => true]])->save());
    liveGame($draft);
    $page = visitGame($draft['game']->slug, 390);

    $page->click('[data-testid="game-start"]');
    waitForScript($page, "document.querySelector('[data-testid=\"game-step-game\"]')?.dataset.round", '0', 10.0);
    pickInGame($page, 0);
    nextInGame($page, "!! document.querySelector('[data-result-locked]')");
    waitForScript($page, 'window.__gis?.prompted === 1', true, 10.0);

    // A tap on the card: Google hands back the token with no button pressed.
    $nonce = $page->script("JSON.parse(document.querySelector('meta[name=\"rg-google-sign-in\"]').content).nonce");
    $page->script('window.__gis.options.callback({ credential: '.json_encode(googleIdToken($nonce)).", select_by: 'user_1tap' })");
    waitForScript($page, "!! document.querySelector('[data-testid=\"game-score\"]') && ! document.querySelector('[data-result-locked]')", true, 10.0);

    expect(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->pluck('provider')->all())->toBe(['google']);

    $page->assertNoJavaScriptErrors();
});

it('draws Google’s button on a page reached in place, the body swapped by wire:navigate, and afresh on one brought back', function () {
    $page = visit('/')->resize(1280, 900);
    $drawn = "document.querySelectorAll('[data-testid=\"google-sign-in\"] [data-testid=\"gis-stub\"]').length";

    waitForScript($page, '!! window.Livewire', true, 10.0);
    $page->script("window.Livewire.navigate('/register')");
    waitForScript($page, "window.location.pathname === '/register' && {$drawn} === 1", true, 10.0);

    $page->script("window.Livewire.navigate('/')");
    waitForScript($page, "window.location.pathname === '/'", true, 10.0);
    // However often the column made it draw before, the page brought back must ask Google again.
    $before = $page->script('window.__gis.buttons');
    $page->script('history.back()');
    // Brought back from Livewire's history, the button is drawn once more — one button, the link hidden under it.
    waitForScript($page, "window.location.pathname === '/register' && {$drawn} === 1 && window.__gis.buttons > {$before}", true, 10.0);

    expect($page->script("document.querySelector('[data-testid=\"social-google\"]').hidden"))->toBeTrue();

    $page->assertNoJavaScriptErrors();
});
