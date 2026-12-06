<?php

use App\Enums\GameFlowStepType;
use App\Models\GameAttempt;
use App\Models\GameFlowStep;
use App\Models\ProjectSettings;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Auth\GoogleSignInButton;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\Cache;

/*
 * Google's own sign-in button, pressed on a page: the ID token it hands the
 * page is posted on, checked, and signed in exactly as a round trip's
 * callback signs in, the page told where to go next. Only while Project
 * settings has it on, never for a signed-in session, and never twice with
 * one token.
 */

beforeEach(function () {
    Cache::flush();
    fakeGoogleSigningKeys();
    $this->settings = ProjectSettings::factory()->create(['feature_flags' => ['google_one_tap' => true, 'allow_games' => true]]);
});

/** The nonce the session gave its pages, as the page hands it to Google. */
function oneTapNonce(): string
{
    return app(GoogleSignInButton::class)->nonce(session()->driver());
}

it('makes the account Google names, signs it in and sends the page back where the button was pressed', function () {
    $nonce = oneTapNonce();

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken($nonce), ...authModalFields('register', '/posts/5')])
        ->assertRedirect('/posts/5');

    $user = User::query()->where('email', 'tapper@gmail.com')->sole();

    $this->assertAuthenticatedAs($user);
    expect(SocialAccount::query()->sole()->provider_user_id)->toBe('google-subject-1')
        // Google runs a Gmail mailbox: the address starts out confirmed.
        ->and($user->hasVerifiedEmail())->toBeTrue();
});

it('signs in the account a Google identity already belongs to', function () {
    $user = User::factory()->create(['email' => 'tapper@gmail.com']);
    SocialAccount::factory()->for($user)->create(['provider' => 'google', 'provider_user_id' => 'google-subject-1']);

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken(oneTapNonce())])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
});

it('signs in once with a token: the nonce it carried is spent', function () {
    $token = googleIdToken(oneTapNonce());

    $this->post('/auth/google/one-tap', ['credential' => $token])->assertRedirect();
    auth()->logout();

    $this->post('/auth/google/one-tap', ['credential' => $token, ...authModalFields('login', '/posts/5')])
        ->assertRedirect('/posts/5')
        ->assertSessionHasErrorsIn('authModal', ['social']);
    $this->assertGuest();
});

it('sends a token it cannot trust back the way a refused round trip goes, the nonce kept for another try', function () {
    $nonce = oneTapNonce();

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken($nonce, ['aud' => 'someone-else']), ...authModalFields('login', '/posts/5')])
        ->assertRedirect('/posts/5')
        ->assertSessionHasErrorsIn('authModal', ['social' => __('auth.social.failed', ['provider' => 'Google'])]);

    $this->assertGuest();
    expect(User::count())->toBe(0);

    // A standalone page's refusal shows on the sign-in page.
    $this->post('/auth/google/one-tap', ['credential' => 'not-a-token'])->assertRedirect(route('login'))->assertSessionHasErrors('social');

    // The page can try again with the same nonce.
    $this->post('/auth/google/one-tap', ['credential' => googleIdToken($nonce)])->assertRedirect();
    $this->assertAuthenticated();
});

it('parks the identity for linking when its address — one Google does not run — belongs to an account made with a password, the page sent to sign in there', function () {
    User::factory()->create(['email' => 'tapper@example.com']);

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken(oneTapNonce(), ['email' => 'tapper@example.com']), ...authModalFields('register', '/posts/5')])
        ->assertRedirect('/posts/5')
        ->assertSessionHas('auth_modal.notice', __('auth.social.pending_link', ['provider' => 'Google']));

    $this->assertGuest();
    expect(SocialAccount::count())->toBe(0);
});

it('answers nothing while the button is off, and sends a session already signed in on, signing nothing in', function () {
    $this->settings->update(['feature_flags' => ['google_one_tap' => false]]);
    app(ProjectSettingsManager::class)->flush();

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken(oneTapNonce())])->assertNotFound();

    $this->settings->update(['feature_flags' => ['google_one_tap' => true]]);
    app(ProjectSettingsManager::class)->flush();
    $member = User::factory()->create();
    $this->actingAs($member);

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken(oneTapNonce()), ...authModalFields('login', '/posts/5')])->assertRedirect('/posts/5');

    $this->assertAuthenticatedAs($member);
    expect(User::count())->toBe(1);
});

it('opens the result of the game a guest signed up for on its lock, back on the game page', function () {
    $draft = publishableGameDraft(1);
    $step = GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::FullResult->value)->sole();
    $step->forceFill(['settings' => [...$step->settings, 'guest_result' => 'hidden', 'offer_result' => false, 'google_card' => true]])->save();
    liveGame($draft);
    $slug = $draft['game']->slug;

    playToResult($slug)
        ->assertSeeHtml('data-testid="game-locked-google-card"')
        ->assertSeeHtml('data-testid="game-signup-google-sign-in"');

    $this->post('/auth/google/one-tap', ['credential' => googleIdToken(oneTapNonce()), '_auth_surface' => 'embedded', '_auth_mode' => 'register', '_auth_return_to' => '/games/'.$slug])
        ->assertRedirect('/games/'.$slug);

    app('auth')->forgetGuards();

    expect(GameAttempt::query()->sole()->user_id)->toBe(User::query()->where('email', 'tapper@gmail.com')->sole()->id);
    $this->get('/games/'.$slug)->assertOk()->assertSee('data-testid="game-score"', false)->assertDontSee('data-result-locked', false);
});

it('draws the site’s Google link inside the place Google’s button goes only while it is on, and hands the page what Google needs only for a guest', function () {
    $this->get('/login')->assertOk()
        ->assertSee('name="rg-google-sign-in"', false)
        ->assertSee('data-testid="google-sign-in"', false)
        ->assertSee('data-testid="social-google"', false);

    $meta = json_decode(html_entity_decode((string) str($this->get('/')->getContent())->match('/name="rg-google-sign-in" content="([^"]+)"/')), true);

    expect($meta)->toMatchArray(['client' => 'testing-google-client-id', 'nonce' => session('auth.google_sign_in_nonce'), 'endpoint' => route('auth.google.one-tap')]);

    $this->settings->update(['feature_flags' => ['google_one_tap' => false]]);
    app(ProjectSettingsManager::class)->flush();

    $this->get('/login')->assertOk()
        ->assertDontSee('name="rg-google-sign-in"', false)
        ->assertDontSee('data-testid="google-sign-in"', false)
        ->assertSee('data-testid="social-google"', false);
});

it('offers Google’s card on the lock only where the step asks for it', function () {
    $draft = publishableGameDraft(1);
    $step = GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::FullResult->value)->sole();
    $step->forceFill(['settings' => [...$step->settings, 'guest_result' => 'hidden']])->save();
    liveGame($draft);

    playToResult($draft['game']->slug)
        ->assertDontSeeHtml('data-testid="game-locked-google-card"')
        ->assertSeeHtml('data-testid="game-signup-google-sign-in"');
});
