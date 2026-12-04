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
    $step->forceFill(['settings' => [...$step->settings, 'guest_result' => 'hidden', ...$settings], ...($texts === [] ? [] : ['texts' => $texts])])->save();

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

it('heads the lock with the player’s numbers, or with the step’s line while the score is off', function (array $settings, array $texts, string $headline) {
    hideResultFromGuests($this->draft, $settings, $texts);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)->assertSeeHtmlInOrder(['data-testid="game-locked-headline"', $headline]);
})->with([
    'the score' => [[], [], '1 of 1'],
    'the site’s line' => [['show_score' => false], [], 'Your result is ready'],
    'the step’s own line' => [['show_score' => false], ['locked_title' => 'Your taste, decoded'], 'Your taste, decoded'],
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

it('follows the step’s own way when asked for a way it does not offer', function () {
    hideResultFromGuests($this->draft, ['offer_feed' => false]);
    liveGame($this->draft);

    playToResult($this->draft['game']->slug)
        ->call('takeOffer', 'feed')
        ->assertRedirect(route('feed'));

    expect(GameAttempt::query()->sole()->onward_at)->toBeNull();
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
