<?php

use App\Actions\Games\ClaimGuestGameAttemptsAction;
use App\Enums\GameAccountOutcome;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Livewire\Games\PlayGame;
use App\Livewire\Games\PreviewGame;
use App\Models\GameEvent;
use App\Models\GameFlowStep;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Games\Play\GameSessionAttempts;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Result Preview asking an anonymous visitor for an account before the
 * result: under the lock, Google, Facebook and Continue with email, the
 * email form opening in place; Not now to the result unless the step lets
 * guests on only with an account. A signed-in player goes straight to the
 * result.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    config()->set('services.google.client_id', 'google-client');
    config()->set('services.google.client_secret', 'google-secret');
    config()->set('services.facebook.client_id', 'facebook-client');
    config()->set('services.facebook.client_secret', 'facebook-secret');
    $this->draft = publishableGameDraft(1);
});

/**
 * The draft live with Landing, the game, a Result Preview asking for an
 * account — these settings and texts its own — and Full Result.
 *
 * @param  array<string, mixed>  $settings
 * @param  array<string, string>  $texts
 */
function signUpBeforeResultGame(array $draft, array $settings = [], array $texts = []): void
{
    replaceFlowSteps($draft['flow'], [GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::ResultPreview, GameFlowStepType::FullResult], settings: [
        'result_preview' => ['ask_signup' => true, ...$settings],
    ]);

    if ($texts !== []) {
        $step = GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::ResultPreview->value)->sole();
        $step->forceFill($texts)->save();
    }

    liveGame($draft);
}

/** The one-round game played by a guest's browser to the step after the game. */
function playToPreview(string $slug): Testable
{
    return Livewire::withCookie((string) config('games.visitor_cookie.name'), str_repeat('p', 40))
        ->test(PlayGame::class, ['slug' => $slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next')
        ->assertSee('data-testid="game-step-result_preview"', false);
}

it('asks a guest under the lock with Google, Facebook and Continue with email, and Not now opens the result', function () {
    signUpBeforeResultGame($this->draft);
    $slug = $this->draft['game']->slug;

    playToPreview($slug)
        ->assertSeeHtmlInOrder([
            'class="rg-game__locked"',
            'Create a free account to see your full result.',
            'name="_auth_return_to" value="/games/'.$slug.'"',
            'data-testid="game-signup-google"',
            'Continue with Google',
            'data-testid="game-signup-facebook"',
            'Continue with Facebook',
            // The email form waits behind its button, opened in place.
            'data-testid="game-signup-email-open"',
            'Continue with email',
            'data-testid="game-signup-email"',
            'Already have an account?',
            'data-testid="game-signup-login"',
            'Almost there',
            'name="password"',
            'Create account',
            'data-testid="game-continue"',
            'Not now — show my result',
        ])
        // The three ways stand together, and the button that would open the result is not there.
        ->assertDontSee('data-testid="game-signup-divider"', false)
        ->assertDontSee('data-signup-screen', false)
        ->assertDontSee('See my profile')
        ->call('continue')
        ->assertSee('data-testid="game-step-full_result"', false);
});

it('reads the prompt and Not now the flow wrote for them', function () {
    signUpBeforeResultGame($this->draft, texts: ['notice' => 'Unlock your profile for free', 'secondary_label' => 'Maybe later']);

    playToPreview($this->draft['game']->slug)
        ->assertSeeHtmlInOrder(['Unlock your profile for free', 'data-testid="game-signup"', 'Maybe later'])
        ->assertDontSee('Create a free account to see your full result.')
        ->assertDontSee('Not now — show my result');
});

it('lets no guest past a preview that needs an account, and offers no Not now', function () {
    signUpBeforeResultGame($this->draft, ['not_now' => false]);

    playToPreview($this->draft['game']->slug)
        ->assertSee('data-testid="game-signup"', false)
        // Pressed twice, it signs up once (resources/js/submit-once.js).
        ->assertSee('data-submit-once', false)
        ->assertDontSee('data-testid="game-continue"', false)
        ->assertDontSee('Not now — show my result')
        // A request that goes round the page moves nothing, and is told nothing about an email.
        ->call('continue')
        ->assertSee('data-testid="game-step-result_preview"', false)
        ->assertDontSee('Leave your email to see your result.');
});

it('lets a guest who signed up in another tab on from the preview still open in this one', function () {
    signUpBeforeResultGame($this->draft, ['not_now' => false]);
    $page = playToPreview($this->draft['game']->slug);

    $user = User::factory()->create();
    app(ClaimGuestGameAttemptsAction::class)->handle($user, GameSessionAttempts::all(session()->driver()), GameAccountOutcome::Registered);
    $this->actingAs($user);

    $page->call('continue')->assertSee('data-testid="game-step-full_result"', false);
});

it('brings a failed sign-up back to the preview with its email form open and its error shown', function () {
    signUpBeforeResultGame($this->draft);
    User::factory()->create(['email' => 'taken@example.test']);
    $key = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::ResultPreview->value)->sole()->key();
    $page = route('games.preview', ['game' => $this->draft['game']->id, 'start' => 'step:'.$key, 'visitor' => 'anonymous'], absolute: false);

    $this->post('/register', [
        'name' => 'Ivan',
        'email' => 'taken@example.test',
        'password' => 'a-long-enough-password',
        'password_confirmation' => 'a-long-enough-password',
        'age_terms' => '1',
        '_auth_surface' => 'embedded',
        '_auth_mode' => 'register',
        '_auth_return_to' => $page,
    ])->assertRedirect($page);

    $html = $this->actingAs($this->draft['admin'])->get($page)->assertOk()->getContent();

    expect($html)->toContain("x-data=\"{ step: 'email', email: 'taken@example.test', password: '', shown: false, mail: true, ")
        ->toContain(e(trans('validation.unique', ['attribute' => 'email'])));
});

it('previews a step without Not now as players see it, a sign-up there taken as done', function () {
    signUpBeforeResultGame($this->draft, ['not_now' => false]);
    $this->actingAs($this->draft['admin']);
    $key = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::ResultPreview->value)->sole()->key();

    Livewire::withQueryParams(['start' => 'step:'.$key, 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('data-testid="game-signup"', false)
        ->assertDontSee('Not now — show my result')
        ->call('signUp', 'register')
        ->assertDispatched('toast')
        ->assertSee('data-testid="game-step-full_result"', false);

    expect(GameEvent::query()->exists())->toBeFalse();
});

it('goes on from a sign-up in a preview as the signed-in player it makes, past the steps only guests see', function () {
    replaceFlowSteps($this->draft['flow'], [GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::ResultPreview, GameFlowStepType::FullResult, GameFlowStepType::Registration], settings: [
        'result_preview' => ['ask_signup' => true, 'not_now' => false],
        'full_result' => ['signup' => 'step'],
    ]);
    $this->actingAs($this->draft['admin']);
    $key = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::ResultPreview->value)->sole()->key();

    Livewire::withQueryParams(['start' => 'step:'.$key, 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->call('signUp', 'register')
        ->assertSee('data-testid="game-step-full_result"', false)
        // The Registration step after it is a guest's: the player the sign-up made goes past it, to the end.
        ->call('continue')
        ->assertDontSee('data-testid="game-step-registration"', false)
        // Played again, the preview is a guest's once more.
        ->call('replay')
        ->assertSet('signedUp', false);
});

it('takes a signed-in player straight to the result', function () {
    signUpBeforeResultGame($this->draft, ['not_now' => false]);
    $this->actingAs(User::factory()->create());

    Livewire::test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next')
        ->assertSee('data-testid="game-step-full_result"', false)
        ->assertDontSee('data-testid="game-step-result_preview"', false)
        ->assertDontSee('data-testid="game-signup"', false);
});

it('brings a guest who signed up on the preview back on the result, their name on the card', function () {
    signUpBeforeResultGame($this->draft, ['not_now' => false]);
    $slug = $this->draft['game']->slug;

    playToPreview($slug);

    // What registering does: the account signed in, the session's guest attempts claimed, back to the game.
    $user = User::factory()->create(['username' => 'unlocked']);
    $this->actingAs($user);
    app(ClaimGuestGameAttemptsAction::class)->handle($user, GameSessionAttempts::all(session()->driver()), GameAccountOutcome::Registered);

    Livewire::test(PlayGame::class, ['slug' => $slug])
        ->assertSee('data-testid="game-step-full_result"', false)
        ->assertSeeHtml('data-testid="game-byline">@unlocked<');
});

it('counts how signing up began on the preview, and no save block screen', function () {
    signUpBeforeResultGame($this->draft);

    playToPreview($this->draft['game']->slug)
        ->call('signUpStarted', 'google')
        ->call('signUpStarted', 'email', 'result');

    expect(GameEvent::query()->where('type', GameEventType::RegistrationCtaClicked)->orderBy('id')->pluck('provider')->all())->toBe(['google', 'email'])
        ->and(GameEvent::query()->where('type', GameEventType::SavePromptClicked)->exists())->toBeFalse();
});

it('keeps the button that opens the result while the preview asks for nothing', function () {
    signUpBeforeResultGame($this->draft, ['ask_signup' => false]);

    playToPreview($this->draft['game']->slug)
        ->assertSeeHtmlInOrder(['class="rg-game__locked"', 'See my profile'])
        ->assertDontSee('data-testid="game-signup"', false)
        ->assertDontSee('Not now — show my result');
});

it('shows the sign-up before the result in a preview, signing nobody up', function () {
    signUpBeforeResultGame($this->draft);
    $this->actingAs($this->draft['admin']);
    $key = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::ResultPreview->value)->sole()->key();

    Livewire::withQueryParams(['start' => 'step:'.$key, 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSeeHtmlInOrder(['data-testid="game-step-result_preview"', 'data-testid="game-signup-google"', 'data-testid="game-signup-email-open"', 'Not now — show my result'])
        ->call('signUp', 'register')
        ->assertDispatched('toast');

    // Previewed as a logged-in player, the step is passed over.
    Livewire::withQueryParams(['start' => 'step:'.$key, 'visitor' => 'authenticated'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertDontSee('data-testid="game-step-result_preview"', false);

    expect(GameEvent::query()->exists())->toBeFalse();
});
