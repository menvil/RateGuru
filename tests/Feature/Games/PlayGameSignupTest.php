<?php

use App\Actions\Games\ChangeGameFlowAction;
use App\Actions\Games\ClaimGuestGameAttemptsAction;
use App\Enums\GameAccountOutcome;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Enums\GameSignupMode;
use App\Livewire\Games\PlayGame;
use App\Livewire\Games\PreviewGame;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameFlowStep;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Games\Flow\GameFlowTemplate;
use App\Support\Games\Play\GameSessionAttempts;
use App\Support\Urls\DisplayHost;
use Livewire\Livewire;

/*
 * The sign-up set into Full Result for an anonymous visitor: the email
 * first, or a provider, then a name and one password, posted to the site's
 * own registration and back to the game.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(1);
});

it('asks an anonymous visitor for the email first, then a name and one password, for the site\'s registration', function () {
    config()->set('services.google.client_id', null);
    config()->set('services.facebook.client_id', null);
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    playToResult($slug)
        ->assertSeeHtmlInOrder([
            // Sharing right under the card, then the sign-up beside it on a wide screen and below it on a phone.
            'data-testid="game-share"',
            'action="'.route('register').'"',
            'data-testid="game-signup"',
            'name="_auth_surface" value="embedded"',
            'name="_auth_mode" value="register"',
            'name="_auth_return_to" value="/games/'.$slug.'"',
            'Keep playing',
            'name="email"',
            'Continue with email',
            'Already have an account?',
            'Almost there',
            'name="name"',
            'name="password"',
            'name="password_confirmation"',
            'Create account',
        ])
        ->assertDontSee('data-testid="game-signup-google"', false)
        ->assertDontSee('data-testid="game-signup-divider"', false);
});

it('offers the providers the site signs people up with ahead of the email, coming back to the game', function () {
    config()->set('services.google.client_id', 'google-client-id');
    config()->set('services.google.client_secret', 'google-client-secret');
    config()->set('services.facebook.client_id', null);
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;
    $redirect = e(route('auth.social.redirect', ['provider' => 'google', '_auth_surface' => 'embedded', '_auth_mode' => 'register', '_auth_return_to' => '/games/'.$slug]));

    playToResult($slug)
        ->assertSeeHtmlInOrder(['href="'.$redirect.'"', 'Continue with Google', 'data-testid="game-signup-divider"', 'name="email"', 'Continue with email'])
        ->assertDontSee('Continue with Facebook');
});

it('sets the same sign-up into the Registration step, under its title, with its own button and log-in link', function () {
    config()->set('services.google.client_id', null);
    config()->set('services.facebook.client_id', null);
    $this->draft['flow'] = app(ChangeGameFlowAction::class)->create($this->draft['admin'], $this->draft['game'], 'Email first', GameFlowTemplate::EmailBeforeResult);
    liveGame($this->draft);

    Livewire::withCookie((string) config('games.visitor_cookie.name'), str_repeat('r', 40))
        ->test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next')
        ->call('continue')->call('continue')
        // Full Result leaves sign-up to the step after it.
        ->assertSee('data-testid="game-step-full_result"', false)
        ->assertDontSee('data-testid="game-signup"', false)
        ->call('continue')
        ->assertSeeHtmlInOrder([
            'data-testid="game-step-registration"',
            'Create your free account',
            'rg-game__signup rg-game__signup--plain',
            'name="email"',
            'Continue with email',
            'Already have an account? Log in',
            'name="password"',
            'Create free account',
            'data-testid="game-continue"',
        ])
        ->assertDontSee('Keep playing');
});

it('asks nothing on the result while its sign-up is off', function () {
    GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', 'full_result')->sole()
        ->forceFill(['settings' => ['signup' => GameSignupMode::None->value]])->save();
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)->assertDontSee('data-testid="game-signup"', false);
});

it('never asks a logged-in player to sign up', function () {
    liveGame($this->draft);
    $this->actingAs(User::factory()->create());

    Livewire::test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next')
        ->assertSee('data-testid="game-step-full_result"', false)
        ->assertDontSee('data-testid="game-signup"', false);
});

it('counts how signing up began, and nothing it does not know', function () {
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->call('signUpStarted', 'email')
        ->call('signUpStarted', 'google')
        ->call('signUpStarted', 'myspace')
        ->call('signUp', 'login')
        // The dialog it opens is named as the game's opener.
        ->assertDispatched('open-auth-modal', mode: 'login', trigger: 'game');

    expect(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->orderBy('id')->pluck('provider')->all())
        ->toBe(['email', 'google', 'login']);
});

it('offers the save block on the result of a version with a Duel: the providers, then an Email button that opens the email form', function () {
    config()->set('services.google.client_id', 'google-client');
    config()->set('services.google.client_secret', 'google-secret');
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}");
    liveDuelGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertSeeHtml('data-signup-screen="result"')
        ->assertSeeHtmlInOrder(['data-testid="game-signup-google"', 'data-testid="game-signup-email-open"', 'data-testid="game-signup-email"', 'Continue with email'])
        // The three ways stand together: no "or" between the providers and the email.
        ->assertDontSee('data-testid="game-signup-divider"', false);
});

it('counts a save block\'s clicks with the screen it stands on, and no screen it does not know', function () {
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}");
    liveDuelGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->call('signUpStarted', 'google', 'result')
        ->call('signUpStarted', 'email', 'result')
        // A screen the page did not draw the block on counts no screen.
        ->call('signUpStarted', 'facebook', 'ladder')
        ->call('signUpStarted', 'facebook', 'nowhere');

    expect(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->orderBy('id')->pluck('provider')->all())->toBe(['google', 'email', 'facebook', 'facebook'])
        ->and(GameEvent::query()->where('type', GameEventType::SavePromptClicked)->orderBy('id')->pluck('provider')->all())->toBe(['result', 'result']);
});

it('counts no save block\'s screen for a signed-in player, shown none', function () {
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}");
    liveDuelGame($this->draft);
    $this->actingAs(User::factory()->create());

    playToResult($this->draft['game']->slug)
        ->assertDontSee('data-signup-screen', false)
        ->call('signUpStarted', 'google', 'result');

    expect(GameEvent::query()->where('type', GameEventType::SavePromptClicked)->count())->toBe(0);
});

it('counts no save block\'s screen on a version without a Duel', function () {
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertDontSee('data-signup-screen', false)
        ->call('signUpStarted', 'email', 'result');

    expect(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->pluck('provider')->all())->toBe(['email'])
        ->and(GameEvent::query()->where('type', GameEventType::SavePromptClicked)->count())->toBe(0);
});

it('asks for no sign-up on a Duel version\'s result when the Duel\'s save reminder leaves the result out', function () {
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}")->forceFill(['settings' => [...GameFlowStepType::Duel->defaultSettings(), 'rungs' => "{$persona->id}:{$set->id}", 'save_screens' => 'ladder,win,lose']])->save();
    liveDuelGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertDontSee('data-testid="game-signup"', false)
        // Nor counts a click on the block it never drew there.
        ->call('signUpStarted', 'google', 'result');

    expect(GameEvent::query()->where('type', GameEventType::SavePromptClicked)->count())->toBe(0);
});

it('brings a failed sign-up back on the step its error belongs to, what was typed kept but the password', function (array $input, string $step, array $message) {
    User::factory()->create(['email' => 'taken@example.test']);
    $page = route('games.preview', ['game' => $this->draft['game']->id, 'start' => 'result:1', 'visitor' => 'anonymous'], absolute: false);

    $this->post('/register', [
        'name' => 'Ivan',
        'email' => 'ivan@example.test',
        'password' => 'a-long-enough-password',
        ...$input,
        '_auth_surface' => 'embedded',
        '_auth_mode' => 'register',
        '_auth_return_to' => $page,
    ])->assertRedirect($page);

    // Followed straight away, the way a browser does, by the admin the preview is for.
    $html = $this->actingAs($this->draft['admin'])->get($page)->assertOk()->getContent();
    $email = $input['email'] ?? 'ivan@example.test';

    expect($html)->toContain("x-data=\"{ step: '{$step}', email: '{$email}'")
        ->toContain(e(trans($message[0], $message[1])))
        ->toContain('value="'.($input['name'] ?? 'Ivan').'"')
        ->not->toContain('a-long-enough-password')
        ->not->toContain('data-auth-modal-open="true"');
})->with([
    'a taken email, on the email' => [['email' => 'taken@example.test', 'password_confirmation' => 'a-long-enough-password', 'age_terms' => '1'], 'email', ['validation.unique', ['attribute' => 'email']]],
    'a short password, on the name and password' => [['password' => 'short', 'password_confirmation' => 'short', 'age_terms' => '1'], 'details', ['validation.min.string', ['attribute' => 'password', 'min' => 8]]],
]);

it('asks about the email first, and posts the password of an account to the site\'s login instead', function () {
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertSeeHtml('data-email-step-url="'.route('auth.email').'"')
        ->assertSeeHtml('x-bind:action="step === \'password\' ? \''.str_replace('/', '\/', route('login')).'\' : \''.str_replace('/', '\/', route('register')).'\'"')
        ->assertSeeHtml('x-on:submit="if (step === &#039;email&#039;) { $event.preventDefault(); ask($el) }"')
        ->assertSeeHtmlInOrder([
            'data-testid="game-signup-email"',
            'data-testid="game-signup-name"',
            'data-testid="game-signin"',
            'Welcome back',
            'autocomplete="current-password"',
            'data-testid="game-signin-forgot"',
            'data-testid="game-signin-submit"',
            'data-testid="game-signin-provider"',
            // The step has no field: its words take the focus, not the link, which would draw a ring around itself.
            'tabindex="-1" data-signin-focus',
            'data-testid="game-signin-set-password"',
        ]);
});

it('brings a failed login from the game back on the password, the email kept and the error shown', function () {
    User::factory()->create(['email' => 'player@example.test']);
    $page = route('games.preview', ['game' => $this->draft['game']->id, 'start' => 'result:1', 'visitor' => 'anonymous'], absolute: false);

    $this->post('/login', [
        'email' => 'player@example.test',
        'password' => 'not-the-password',
        '_auth_surface' => 'embedded',
        '_auth_mode' => 'login',
        '_auth_return_to' => $page,
    ])->assertRedirect($page);

    $html = $this->actingAs($this->draft['admin'])->get($page)->assertOk()->getContent();

    expect($html)->toContain("x-data=\"{ step: 'password', email: 'player@example.test'")
        ->toContain('action="'.route('login').'"')
        ->toContain('name="_auth_mode" value="login"')
        // "Forgot your password?" has the address before any script fills it in.
        ->and(livewireDom($html)->evaluate('string(//form[@data-testid="game-password-link"]//input[@name="email"]/@value)'))->toBe('player@example.test')
        ->and($html)
        ->toContain(e(trans('auth.failed')))
        ->not->toContain('not-the-password')
        ->not->toContain('data-auth-modal-open="true"');
});

it('logs a player in from the game and back on their result, theirs', function () {
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;
    $user = User::factory()->create(['email' => 'returning@example.test', 'username' => 'returning']);

    playToResult($slug);

    $this->post('/login', [
        'email' => 'returning@example.test',
        'password' => 'password',
        '_auth_surface' => 'embedded',
        '_auth_mode' => 'login',
        '_auth_return_to' => '/games/'.$slug,
    ])->assertRedirect('/games/'.$slug);

    $this->assertAuthenticatedAs($user);

    Livewire::test(PlayGame::class, ['slug' => $slug])
        ->assertSeeHtml('data-testid="game-byline">@returning<')
        ->assertDontSeeHtml('data-testid="game-signup"');
});

it('names the refusal as the unticked box’s description in a game', function () {
    $page = route('games.preview', ['game' => $this->draft['game']->id, 'start' => 'result:1', 'visitor' => 'anonymous'], absolute: false);

    $this->post('/register', [
        'name' => 'Ivan',
        'email' => 'ivan@example.test',
        'password' => 'a-long-enough-password',
        'password_confirmation' => 'a-long-enough-password',
        '_auth_surface' => 'embedded',
        '_auth_mode' => 'register',
        '_auth_return_to' => $page,
    ])->assertRedirect($page);

    $dom = livewireDom($this->actingAs($this->draft['admin'])->get($page)->assertOk()->getContent());
    $box = $dom->query('//input[@name="age_terms"][@aria-invalid="true"]')->item(0);

    expect($box)->not->toBeNull()
        ->and($dom->query('//*[@id="'.$box->getAttribute('aria-describedby').'"][contains(., "'.__('auth.register.age_terms_required').'")]')->length)->toBe(1);
});

it('signs nobody up in a preview', function () {
    $this->actingAs($this->draft['admin']);

    Livewire::withQueryParams(['start' => 'result:1', 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('data-testid="game-signup"', false)
        ->assertSee('else { $event.preventDefault(); $wire.signUp(step === &#039;password&#039; ? &#039;login&#039; : &#039;register&#039;) }', false)
        ->call('signUpStarted', 'email')
        ->call('signUp', 'register')
        ->assertDispatched('toast');

    expect(GameEvent::query()->exists())->toBeFalse();
});

it('puts a logged-in player\'s @name on the card, and shares their own result', function () {
    liveGame($this->draft);
    $this->actingAs(User::factory()->create(['username' => 'ivan']));

    $page = Livewire::test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next');
    $attempt = GameAttempt::query()->sole();

    $page->assertSeeHtml('data-testid="game-byline">@ivan<')
        ->assertSeeHtml(e(route('games.player-result', ['slug' => $this->draft['game']->slug, 'attempt' => $attempt->public_id])))
        ->assertSeeHtml(e(route('games.player-share', ['slug' => $this->draft['game']->slug, 'attempt' => $attempt->public_id, 'provider' => 'x'])))
        ->assertDontSeeHtml('data-testid="game-named"');
});

it('tells a guest who signed up from the result that their name is on the card now', function () {
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    playToResult($slug)->assertSeeHtml('data-testid="game-byline">'.DisplayHost::of(url('/')).'<');

    // What registering does: the account signed in, the session's guest attempts claimed.
    $user = User::factory()->create(['username' => 'newbie']);
    $this->actingAs($user);
    app(ClaimGuestGameAttemptsAction::class)->handle($user, GameSessionAttempts::all(session()->driver()), GameAccountOutcome::Registered);

    Livewire::test(PlayGame::class, ['slug' => $slug])
        ->assertSeeHtml('data-testid="game-byline">@newbie<')
        // The @name reads its own way in the sentence, its @ in front on a page read right to left; the
        // sentence is one item of the row beside the tick, so the space before the @name stays a space.
        ->assertSeeHtml('<span>Your name is on the card now: <bdi>@newbie</bdi></span>')
        ->assertDontSeeHtml('data-testid="game-signup"');
});

it('names nobody on the card of a guest attempt no account has claimed, whoever is signed in to look at it', function () {
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    playToResult($slug);
    // Started longer ago than signing in claims an attempt for.
    GameAttempt::query()->sole()->forceFill(['started_at' => now()->subHours((int) config('games.attribution_hours') + 1)])->save();

    $user = User::factory()->create(['username' => 'viewer']);
    $this->actingAs($user);

    expect(app(ClaimGuestGameAttemptsAction::class)->handle($user, GameSessionAttempts::all(session()->driver()), GameAccountOutcome::SignedIn))->toBe(0);

    $attempt = GameAttempt::query()->sole();

    // As its shared page names nobody, so does the card, and the link shared is the profile's page.
    Livewire::test(PlayGame::class, ['slug' => $slug])
        ->assertSee('data-testid="game-step-full_result"', false)
        ->assertSeeHtml('data-testid="game-byline">'.DisplayHost::of(url('/')).'<')
        ->assertDontSeeHtml('@viewer')
        ->assertSeeHtml('value="'.e(route('games.result', ['slug' => $slug, 'version' => 1, 'profile' => $attempt->profile_key])).'"')
        ->assertDontSeeHtml(e(route('games.player-result', ['slug' => $slug, 'attempt' => $attempt->public_id])).'"');
});

it('counts a copied link only once the clipboard took it, and otherwise offers the link to copy by hand', function () {
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    $share = playToResult($slug)->html();

    expect($share)->toContain('await navigator.clipboard.writeText(this.$refs.url.value);')
        // Counted after the copy, never beside it.
        ->and($share)->toMatch('/writeText\(this\.\$refs\.url\.value\);\s+\} catch \(error\) \{\s+this\.failed = true;[\s\S]+?return;\s+\}\s+this\.copied = true;[\s\S]+?this\.\$wire\.shared\(\'copy_link\'\);/')
        ->and(substr_count($share, "shared('copy_link')"))->toBe(1)
        ->and($share)->toContain('data-testid="game-share-copy-fallback"')
        ->and($share)->toContain('value="'.e(route('games.result', ['slug' => $slug, 'version' => 1, 'profile' => GameAttempt::query()->sole()->profile_key])).'"')
        ->and($share)->toContain('Could not copy automatically. Select and copy manually.');
});
