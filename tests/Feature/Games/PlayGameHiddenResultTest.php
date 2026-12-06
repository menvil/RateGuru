<?php

use App\Actions\Games\ClaimGuestGameAttemptsAction;
use App\Enums\GameAccountOutcome;
use App\Enums\GameEventType;
use App\Enums\GameFlowStepType;
use App\Livewire\Games\PlayGame;
use App\Livewire\Games\PreviewGame;
use App\Models\GameAttempt;
use App\Models\GameEvent;
use App\Models\GameFlowStep;
use App\Models\ProjectSettings;
use App\Models\User;
use App\Support\Games\Play\GameSessionAttempts;
use Laravel\Socialite\Facades\Socialite;
use Livewire\Livewire;

/*
 * Full Result keeping the result from a guest until they sign up: the lock,
 * the sign-up drawn short, what the step offers meanwhile in its order, and
 * Not now — the result theirs on that attempt from then on. A signed-in
 * player sees the result as always.
 */

beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->draft = publishableGameDraft(1);
});

/**
 * The draft's Full Result hiding the result from guests, these settings and texts its own.
 *
 * @param  array<string, mixed>  $settings
 * @param  array<string, string>  $texts
 */
function hideResultFromGuests(array $draft, array $settings = [], array $texts = []): GameFlowStep
{
    $step = GameFlowStep::query()->where('flow_id', $draft['flow']->id)->where('type', GameFlowStepType::FullResult->value)->sole();
    $merged = [...$step->settings, 'guest_result' => 'hidden', ...$settings];

    // A setting given as null is left out, as a step saved before it was asked has none.
    foreach (array_keys(array_filter($settings, fn (mixed $value): bool => $value === null)) as $key) {
        unset($merged[$key]);
    }

    $step->forceFill(['settings' => $merged, ...($texts === [] ? [] : ['texts' => $texts])])->save();

    return $step;
}

it('keeps the result from a guest: the lock, the sign-up drawn short, then what it offers in its order, then Not now', function () {
    hideResultFromGuests($this->draft, ['offer_post' => true, 'offer_feed' => true, 'offer_replay' => true, 'offer_order' => 'feed,post,replay,duel']);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertSeeHtmlInOrder([
            'data-result-locked',
            'data-testid="game-locked-headline"',
            'data-testid="game-locked-prompt"',
            'Create a free account to see your full result.',
            'data-testid="game-signup-email-open"',
            'data-testid="game-locked-more"',
            'Not now?',
            'data-testid="game-offer-feed"',
            'data-testid="game-offer-post"',
            'data-testid="game-replay"',
            'data-testid="game-reveal-result"',
            'Not now — show my result',
        ])
        // The result itself is not drawn, nor what would give it away; no Duel follows, so no challenge.
        ->assertDontSee('data-testid="game-profile"', false)
        ->assertDontSee('data-testid="game-share"', false)
        ->assertDontSee('data-testid="game-duel-challenge"', false);
});

it('shows the result once the guest chooses Not now, and keeps it theirs on this attempt', function () {
    hideResultFromGuests($this->draft);
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    playToResult($slug)
        ->call('revealResult')
        ->assertDontSee('data-result-locked', false)
        ->assertSee('data-testid="game-profile"', false);

    expect(GameAttempt::query()->sole()->result_revealed_at)->not->toBeNull()
        ->and(GameEvent::query()->where('type', GameEventType::ResultRevealed)->count())->toBe(1);

    // Back on the page later: still theirs.
    Livewire::withCookie((string) config('games.visitor_cookie.name'), str_repeat('s', 40))
        ->test(PlayGame::class, ['slug' => $slug])
        ->assertSee('data-testid="game-profile"', false);
});

it('offers no Not now when the step leaves it out, and lets no guest past the lock', function () {
    hideResultFromGuests($this->draft, ['offer_result' => false]);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertDontSee('data-testid="game-reveal-result"', false)
        // Requests that go round the page change nothing.
        ->call('revealResult')
        ->call('continue')
        ->assertSee('data-result-locked', false)
        ->assertDontSee('data-testid="game-profile"', false);

    expect(GameAttempt::query()->sole()->result_revealed_at)->toBeNull();
});

it('heads the lock with the step’s own headline, the numbers under it while the score shows; without one, the numbers or the site’s line', function (array $settings, array $texts, string $headline, ?string $score) {
    hideResultFromGuests($this->draft, $settings, $texts);
    liveGame($this->draft);

    $play = playToResult($this->draft['game']->slug)->assertSeeHtmlInOrder(['data-testid="game-locked-headline"', $headline]);

    $score === null
        ? $play->assertDontSeeHtml('data-testid="game-locked-score"')
        : $play->assertSeeHtmlInOrder(['data-testid="game-locked-headline"', $headline, 'data-testid="game-locked-score"', $score]);
})->with([
    'the score' => [[], [], '1 of 1', null],
    'the site’s line' => [['lock_shows_score' => false], [], 'Your result is ready', null],
    'the step’s own line' => [['lock_shows_score' => false], ['locked_title' => 'Your taste, decoded'], 'Your taste, decoded', null],
    'the step’s own line over the score' => [[], ['locked_title' => 'Your eye, measured'], 'Your eye, measured', '1 of 1'],
]);

it('takes a guest on to the feed or the post it offers, as a way on, and nowhere it does not offer', function () {
    hideResultFromGuests($this->draft, ['offer_feed' => true, 'offer_post' => true]);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->call('takeOffer', 'feed')
        ->assertRedirect(route('feed'));

    $attempt = GameAttempt::query()->sole();

    expect($attempt->onward_kind?->value)->toBe('feed')
        ->and($attempt->onward_at)->not->toBeNull();
});

it('sends a guest asking for a way it does not offer to the feed, crediting nothing, never by the step’s own way on', function () {
    hideResultFromGuests($this->draft, ['offer_feed' => false, 'onward' => 'post']);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->call('takeOffer', 'feed')
        ->assertRedirect(route('feed'));

    expect(GameAttempt::query()->sole()->onward_at)->toBeNull();

    playToResult($this->draft['game']->slug)
        ->call('leave', 'step')
        ->assertRedirect(route('feed'));

    expect(GameAttempt::query()->where('onward_at', '!=', null)->exists())->toBeFalse();
});

it('names no profile in the lock’s own words', function () {
    hideResultFromGuests($this->draft, [], ['locked_prompt' => 'Sign up to meet your {profile} self']);
    liveGame($this->draft);
    $html = playToResult($this->draft['game']->slug)->html();

    // The name reads its own way where it stands, and stands empty.
    expect($html)->toContain('Sign up to meet your <bdi></bdi> self');
});

it('keeps the result from the guest on the steps after it too: no profile in their words, nothing to share', function () {
    replaceFlowSteps($this->draft['flow'], [GameFlowStepType::Landing, GameFlowStepType::Game, GameFlowStepType::FullResult, GameFlowStepType::Share], settings: [
        'full_result' => ['guest_result' => 'hidden'],
    ]);
    $this->actingAs($this->draft['admin']);
    $share = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::Share->value)->sole();
    $share->forceFill(['body' => 'I got {profile} in {game}'])->save();

    Livewire::withQueryParams(['start' => 'step:'.$share->key(), 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('data-testid="game-step-share"', false)
        ->assertSeeHtml('I got <bdi></bdi> in ')
        ->assertDontSee('data-testid="game-share"', false);
});

it('sends a guest to the post it offers, credited as the way on to that post', function () {
    hideResultFromGuests($this->draft, ['offer_post' => true]);
    liveGame($this->draft);

    $page = playToResult($this->draft['game']->slug)->assertSee('data-testid="game-offer-post"', false);
    $page->call('takeOffer', 'post');

    $attempt = GameAttempt::query()->sole();

    expect($attempt->onward_kind?->value)->toBe('post')
        ->and($attempt->onward_post_id)->not->toBeNull();
    $page->assertRedirect(route('posts.show', ['post' => $attempt->onward_post_id, 'vote' => 1]));
});

it('lets no guest play again from the lock that does not offer it, and leaves the page as it was', function () {
    hideResultFromGuests($this->draft, ['offer_replay' => false]);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->call('replay')
        ->assertSet('unavailable', null)
        ->assertSee('data-result-locked', false);

    expect(GameAttempt::query()->count())->toBe(1)
        ->and(GameEvent::query()->where('type', GameEventType::Replay)->exists())->toBeFalse();
});

it('lets a guest play again from the lock when it offers that', function () {
    hideResultFromGuests($this->draft, ['offer_replay' => true]);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertSee('data-testid="game-replay"', false)
        ->call('replay')
        ->assertDontSee('data-result-locked', false);

    expect(GameEvent::query()->where('type', GameEventType::Replay)->count())->toBe(1);
});

it('shows a signed-in player the result as always', function () {
    hideResultFromGuests($this->draft);
    liveGame($this->draft);
    $this->actingAs(User::factory()->create());

    Livewire::test(PlayGame::class, ['slug' => $this->draft['game']->slug])
        ->call('init')->call('continue')->call('choose', 0)->call('next')
        ->assertSee('data-testid="game-profile"', false)
        ->assertDontSee('data-result-locked', false);
});

it('opens the result for a guest who signed up on the lock, their name on the card', function () {
    hideResultFromGuests($this->draft, ['offer_result' => false]);
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    playToResult($slug)->assertSee('data-result-locked', false);

    $user = User::factory()->create(['username' => 'unlocked']);
    $this->actingAs($user);
    app(ClaimGuestGameAttemptsAction::class)->handle($user, GameSessionAttempts::all(session()->driver()), GameAccountOutcome::Registered);

    Livewire::test(PlayGame::class, ['slug' => $slug])
        ->assertDontSee('data-result-locked', false)
        ->assertSeeHtml('data-testid="game-byline">@unlocked<');
});

it('shows the score and the profile on the card once a hidden result is the visitor’s, whatever the lock kept back', function (string $how) {
    hideResultFromGuests($this->draft, ['lock_shows_score' => false, 'lock_shows_profile' => false, 'offer_result' => true]);
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;

    $play = playToResult($slug)
        ->assertSeeHtml('data-result-locked')
        ->assertDontSeeHtml('data-testid="game-locked-score"')
        ->assertSeeHtmlInOrder(['data-testid="game-locked-headline"', 'Your result is ready']);

    if ($how === 'not now') {
        $play = $play->call('revealResult');
    } else {
        $user = User::factory()->create();
        $this->actingAs($user);
        app(ClaimGuestGameAttemptsAction::class)->handle($user, GameSessionAttempts::all(session()->driver()), GameAccountOutcome::Registered);
        $play = Livewire::test(PlayGame::class, ['slug' => $slug]);
    }

    $play->assertDontSeeHtml('data-result-locked')
        ->assertSeeHtml('data-testid="game-profile"')
        ->assertSeeHtml('data-testid="game-score"');
})->with(['signed up', 'not now']);

it('shows the score and the profile on a card shown to everyone, whatever the step once said about them', function () {
    $step = GameFlowStep::query()->where('flow_id', $this->draft['flow']->id)->where('type', GameFlowStepType::FullResult->value)->sole();
    $step->forceFill(['settings' => [...$step->settings, 'show_score' => false, 'show_profile' => false]])->save();
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertDontSeeHtml('data-result-locked')
        ->assertSeeHtml('data-testid="game-profile"')
        ->assertSeeHtml('data-testid="game-score"');
});

it('names the profile in the lock before sign-up only where the step shows the title, and the score only where it shows the score', function (array $settings, bool $profile, bool $score) {
    hideResultFromGuests($this->draft, $settings, ['locked_title' => 'Your eye, measured']);
    liveGame($this->draft);

    $play = playToResult($this->draft['game']->slug)->assertSeeHtml('data-result-locked')->assertDontSeeHtml('data-testid="game-profile-description"');

    $profile ? $play->assertSeeHtml('data-testid="game-locked-profile"') : $play->assertDontSeeHtml('data-testid="game-locked-profile"');
    $score ? $play->assertSeeHtml('data-testid="game-locked-score"') : $play->assertDontSeeHtml('data-testid="game-locked-score"');
})->with([
    'nothing' => [['lock_shows_score' => false, 'lock_shows_profile' => false], false, false],
    'the score' => [['lock_shows_score' => true, 'lock_shows_profile' => false], false, true],
    'the title' => [['lock_shows_score' => false, 'lock_shows_profile' => true], true, false],
    'both' => [['lock_shows_score' => true, 'lock_shows_profile' => true], true, true],
    // A step saved before the lock had its own switches: the score as Show score said, no title.
    'saved before, the score off' => [['lock_shows_score' => null, 'lock_shows_profile' => null, 'show_score' => false], false, false],
    'saved before, the score on' => [['lock_shows_score' => null, 'lock_shows_profile' => null, 'show_score' => true], false, true],
]);

it('shows the result on the game page a guest comes back to after signing up on the lock, by email or through Google', function (string $way) {
    hideResultFromGuests($this->draft, ['offer_result' => false]);
    liveGame($this->draft);
    $slug = $this->draft['game']->slug;
    $back = ['_auth_surface' => 'embedded', '_auth_mode' => 'register', '_auth_return_to' => '/games/'.$slug];

    playToResult($slug)->assertSee('data-result-locked', false);

    if ($way === 'email') {
        $this->post('/register', ['name' => 'Locked Out', 'email' => 'locked@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'age_terms' => '1', ...$back])
            ->assertRedirect('/games/'.$slug);
    } else {
        Socialite::fake('google');
        $this->get('/auth/google?'.http_build_query($back))->assertRedirect();
        Socialite::fake('google', fakeSocialiteUser(['id' => 'subject-77', 'email' => 'locked@example.com']));
        $this->get(socialCallbackUrl('google'))->assertRedirect('/games/'.$slug);
    }

    // The browser's next request reads the account afresh, as a request of its own does.
    app('auth')->forgetGuards();

    expect(GameAttempt::query()->sole()->user_id)->toBe(User::query()->where('email', 'locked@example.com')->sole()->id);

    $this->get('/games/'.$slug)->assertOk()
        ->assertSee('data-testid="game-step-full_result"', false)
        ->assertSee('data-testid="game-score"', false)
        ->assertDontSee('data-result-locked', false);
})->with(['email', 'google']);

it('offers the Duel’s challenge among what it offers when a Duel follows, accepting it a way on', function () {
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}");
    hideResultFromGuests($this->draft, ['offer_result' => false]);
    liveDuelGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertSeeHtmlInOrder(['data-result-locked', 'data-testid="game-locked-more"', 'data-testid="game-duel-challenge"'])
        ->call('acceptDuel')
        ->assertDontSee('data-result-locked', false)
        ->assertSee('data-testid="game-step-duel"', false);
});

it('lets a guest into the Duel past the lock only when it offers the challenge', function () {
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}");
    hideResultFromGuests($this->draft, ['offer_duel' => false, 'offer_result' => false]);
    liveDuelGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->assertDontSee('data-testid="game-duel-challenge"', false)
        ->call('acceptDuel')
        ->assertSee('data-result-locked', false)
        ->assertDontSee('data-testid="game-step-duel"', false);
});

it('previews the Duel’s challenge among what the lock offers when a Duel follows', function () {
    $persona = User::factory()->persona()->create();
    $set = duelSetAnsweredBy($this->draft, 'Duel A', $persona, 1);
    addDuelStep($this->draft, "{$persona->id}:{$set->id}");
    hideResultFromGuests($this->draft, ['offer_result' => false]);
    $this->actingAs($this->draft['admin']);

    Livewire::withQueryParams(['start' => 'result:1', 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSeeHtmlInOrder(['data-result-locked', 'data-testid="game-locked-more"', 'data-testid="game-duel-challenge"'])
        ->call('acceptDuel')
        ->assertSee('data-testid="game-step-duel"', false);

    expect(GameEvent::query()->exists())->toBeFalse();
});

it('previews the lock, and the result once Not now is chosen there', function () {
    hideResultFromGuests($this->draft);
    $this->actingAs($this->draft['admin']);

    Livewire::withQueryParams(['start' => 'result:1', 'visitor' => 'anonymous'])->test(PreviewGame::class, ['game' => $this->draft['game']->id])
        ->assertSee('data-result-locked', false)
        ->call('revealResult')
        ->assertSee('data-testid="game-profile"', false)
        ->call('takeOffer', 'feed')
        ->assertDispatched('toast');

    expect(GameEvent::query()->exists())->toBeFalse();
});
